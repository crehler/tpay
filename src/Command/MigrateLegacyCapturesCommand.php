<?php

declare(strict_types=1);

/**
 * @copyright 2026 Crehler Sp. z o.o.
 * @link https://crehler.com/
 * @license proprietary
 * support@crehler.com
 */

namespace Crehler\Tpay\Command;

use Crehler\PaymentBundle\Domain\Constant\PaymentCustomFields;
use Crehler\Tpay\Handler\{BankHandler, BlikHandler, CardHandler, TpayHandler};
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\{ArrayParameterType, Connection, ParameterType};
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransactionCapture\OrderTransactionCaptureStates;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Throwable;

use function array_column;
use function array_diff;
use function array_filter;
use function array_map;
use function array_values;
use function count;
use function explode;
use function implode;
use function in_array;
use function json_encode;
use function sprintf;
use function trim;

use const JSON_THROW_ON_ERROR;

/**
 * One-off, idempotent backfill of the native order_transaction_capture for Tpay
 * transactions paid before the upgrade.
 *
 * The admin refund module (cr-payment-refund) and the native refund flow need a capture
 * (refund.capture_id is a required FK). For new payments it is created by
 * CrehlerPaymentBundle's CreateCaptureOnPaidSubscriber → CaptureManager when the
 * transaction enters "paid": one full-amount capture in state "completed" with the
 * gateway payment id as external reference. Historical transactions never went through
 * that transition, so they have no capture and cannot be refunded. This command creates
 * exactly the same capture for them.
 *
 * Scope: LIVE-version transactions of Tpay payment methods, with crehler_payment_gateway_id
 * set (run crehler:tpay:migrate-legacy-transaction-ids first), in one of the selected
 * states (default: paid, refunded_partially) and without any capture yet.
 *   - paid_partially is not supported: no Tpay code path produces it and the captured
 *     amount would be unknown (a full-amount capture would overstate what is refundable).
 *   - refunded is opt-in (--states=…,refunded): the capture would expose the full amount as
 *     refundable until the refund history is recorded (crehler:tpay:migrate-refunds only
 *     knows refunds kept in custom fields), which risks a double refund.
 *
 * Plain DBAL on purpose: a bulk insert on thousands of historical rows through the DAL
 * would fire entity-written events, flows and indexers per capture. Rows are complete
 * (version ids, created_at, state id resolved from the capture state machine, amount
 * copied verbatim from the transaction's CalculatedPrice JSON). Every created capture is
 * marked in custom_fields, so --revert can remove exactly those that have no refunds.
 */
#[AsCommand(
    name: 'crehler:tpay:migrate-legacy-captures',
    description: 'Create the missing order transaction captures for historical Tpay transactions',
)]
final class MigrateLegacyCapturesCommand extends Command
{
    public const MARKER = 'crehler_tpay_legacy_capture';

    private const TPAY_HANDLERS = [
        BankHandler::class,
        BlikHandler::class,
        CardHandler::class,
        TpayHandler::class,
    ];

    private const ALLOWED_STATES = [
        OrderTransactionStates::STATE_PAID,
        OrderTransactionStates::STATE_PARTIALLY_REFUNDED,
        OrderTransactionStates::STATE_REFUNDED,
    ];

    private const DEFAULT_STATES = OrderTransactionStates::STATE_PAID . ',' . OrderTransactionStates::STATE_PARTIALLY_REFUNDED;

    private const DEFAULT_BATCH_SIZE = 500;
    private const SAMPLE_SIZE = 3;

    private const GATEWAY_ID_SET = "JSON_TYPE(JSON_EXTRACT(ot.custom_fields, '$." . PaymentCustomFields::GATEWAY_PAYMENT_ID . "')) = 'STRING'"
        . " AND JSON_UNQUOTE(JSON_EXTRACT(ot.custom_fields, '$." . PaymentCustomFields::GATEWAY_PAYMENT_ID . "')) <> ''";

    // Uses the fk.order_transaction_capture.order_transaction_id index.
    private const NO_CAPTURE = 'NOT EXISTS (SELECT 1 FROM `order_transaction_capture` c'
        . ' WHERE c.order_transaction_id = ot.id AND c.order_transaction_version_id = ot.version_id)';

    public function __construct(
        private readonly Connection $connection,
        #[Autowire(service: 'monolog.logger.crehler_tpay')]
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only report counts and sample transaction ids, write nothing')
            ->addOption('states', null, InputOption::VALUE_REQUIRED, 'Comma-separated transaction states to backfill (paid, refunded_partially, refunded)', self::DEFAULT_STATES)
            ->addOption('batch-size', null, InputOption::VALUE_REQUIRED, 'Rows per batch (keyset pagination by id)', (string) self::DEFAULT_BATCH_SIZE)
            ->addOption('revert', null, InputOption::VALUE_NONE, 'Delete captures created by this command that have no refunds');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');
        $batchSize = (int) $input->getOption('batch-size');
        if ($batchSize < 1 || $batchSize > 5000) {
            $io->error('--batch-size must be between 1 and 5000');

            return Command::INVALID;
        }

        if ((bool) $input->getOption('revert')) {
            return $this->revert($io, $dryRun);
        }

        $states = array_values(array_filter(array_map(static fn (string $state): string => trim($state), explode(',', (string) $input->getOption('states')))));
        $invalid = array_diff($states, self::ALLOWED_STATES);
        if ($states === [] || $invalid !== []) {
            $io->error(sprintf('--states accepts only: %s (got: %s)', implode(', ', self::ALLOWED_STATES), implode(', ', $invalid)));

            return Command::INVALID;
        }

        $paymentMethodIds = $this->loadTpayPaymentMethodIds();
        if ($paymentMethodIds === []) {
            $io->warning('No payment method with a Tpay handler found — nothing to migrate.');

            return Command::SUCCESS;
        }

        $captureStateId = $this->loadCaptureCompletedStateId();
        if ($captureStateId === null) {
            $io->error('Capture state "completed" not found in the order_transaction_capture.state machine.');

            return Command::FAILURE;
        }

        $stats = $this->collectStats($paymentMethodIds);
        $selected = 0;
        $rows = [];
        foreach ($stats as $state => $row) {
            $isSelected = in_array($state, $states, true);
            $selected += $isSelected ? $row['toCreate'] : 0;
            $rows[] = [sprintf('%s%s', $state, $isSelected ? '' : ' (not selected)') => sprintf(
                'transactions: %d, without gateway id: %d, with capture: %d, to create: %d',
                $row['total'],
                $row['noGatewayId'],
                $row['withCapture'],
                $row['toCreate'],
            )];
        }

        $io->title(sprintf('Legacy Tpay captures%s', $dryRun ? ' (dry run)' : ''));
        $io->definitionList(
            ['Tpay payment methods' => (string) count($paymentMethodIds)],
            ['Selected states' => implode(', ', $states)],
            ...$rows,
        );
        $io->text(sprintf('Captures to create: %d', $selected));

        $stateIds = $this->loadTransactionStateIds($states);

        if ($dryRun) {
            $sample = array_map(
                static fn (array $row): string => Uuid::fromBytesToHex($row['id']),
                $this->fetchBatch($paymentMethodIds, $stateIds, null, self::SAMPLE_SIZE),
            );
            $io->listing($sample === [] ? ['(none)'] : $sample);
            $io->note('Dry run — no rows were changed.');
            $this->logger->info('Tpay legacy capture migration: dry run', [
                'states' => $states,
                'toCreate' => $selected,
                'sample' => $sample,
            ]);

            return Command::SUCCESS;
        }

        $this->logger->info('Tpay legacy capture migration: started', ['states' => $states, 'toCreate' => $selected, 'batchSize' => $batchSize]);

        $created = 0;
        $lastId = null;
        $progress = $io->createProgressBar($selected);
        $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(Defaults::STORAGE_DATE_TIME_FORMAT);
        $customFields = json_encode([self::MARKER => true], JSON_THROW_ON_ERROR);

        while (($batch = $this->fetchBatch($paymentMethodIds, $stateIds, $lastId, $batchSize)) !== []) {
            $ids = array_column($batch, 'id');
            $lastId = $ids[count($ids) - 1];
            $affected = 0;

            $this->connection->beginTransaction();
            try {
                foreach ($ids as $transactionId) {
                    // DBAL: per-row INSERT … SELECT re-checks every condition (LIVE, gateway id, no capture)
                    // at write time, so a capture created meanwhile by CaptureManager is never duplicated.
                    $affected += (int) $this->connection->executeStatement(
                        'INSERT INTO `order_transaction_capture`
                            (id, version_id, order_transaction_id, order_transaction_version_id, state_id,
                             external_reference, amount, custom_fields, created_at, updated_at)
                         SELECT :captureId, :liveVersion, ot.id, ot.version_id, :stateId,
                                JSON_UNQUOTE(JSON_EXTRACT(ot.custom_fields, \'$.' . PaymentCustomFields::GATEWAY_PAYMENT_ID . '\')),
                                ot.amount, :customFields, :now, NULL
                           FROM `order_transaction` ot
                          WHERE ot.id = :transactionId
                            AND ot.version_id = :liveVersion
                            AND ot.payment_method_id IN (:paymentMethodIds)
                            AND ot.state_id IN (:stateIds)
                            AND ot.amount IS NOT NULL
                            AND ' . self::GATEWAY_ID_SET . '
                            AND ' . self::NO_CAPTURE,
                        [
                            'captureId' => Uuid::randomBytes(),
                            'liveVersion' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
                            'stateId' => $captureStateId,
                            'customFields' => $customFields,
                            'now' => $now,
                            'transactionId' => $transactionId,
                            'paymentMethodIds' => $paymentMethodIds,
                            'stateIds' => $stateIds,
                        ],
                        [
                            'captureId' => ParameterType::BINARY,
                            'liveVersion' => ParameterType::BINARY,
                            'stateId' => ParameterType::BINARY,
                            'transactionId' => ParameterType::BINARY,
                            'paymentMethodIds' => ArrayParameterType::BINARY,
                            'stateIds' => ArrayParameterType::BINARY,
                        ],
                    );
                }
                $this->connection->commit();
            } catch (Throwable $exception) {
                $this->connection->rollBack();
                $this->logger->error('Tpay legacy capture migration: batch failed', [
                    'lastId' => Uuid::fromBytesToHex($lastId),
                    'exception' => $exception,
                ]);

                throw $exception;
            }

            $created += $affected;
            $progress->advance(count($ids));
            $this->logger->debug('Tpay legacy capture migration: batch done', [
                'batchRows' => count($ids),
                'created' => $affected,
                'lastId' => Uuid::fromBytesToHex($lastId),
            ]);
        }

        $progress->finish();
        $io->newLine(2);

        $this->logger->info('Tpay legacy capture migration: finished', ['created' => $created]);
        $io->success(sprintf('Done. Captures created: %d. Next: crehler:tpay:migrate-refunds.', $created));

        return Command::SUCCESS;
    }

    private function revert(SymfonyStyle $io, bool $dryRun): int
    {
        $where = 'JSON_TYPE(JSON_EXTRACT(c.custom_fields, \'$.' . self::MARKER . '\')) = \'BOOLEAN\''
            . ' AND JSON_EXTRACT(c.custom_fields, \'$.' . self::MARKER . '\') = JSON_EXTRACT(\'true\', \'$\')'
            . ' AND NOT EXISTS (SELECT 1 FROM `order_transaction_capture_refund` r WHERE r.capture_id = c.id AND r.capture_version_id = c.version_id)';

        // DBAL: counts / deletes only rows marked by this command; the marker lives in custom_fields.
        $count = (int) $this->connection->fetchOne(
            'SELECT /*+ MAX_EXECUTION_TIME(20000) */ COUNT(*) FROM `order_transaction_capture` c WHERE ' . $where,
        );
        $io->title(sprintf('Revert legacy Tpay captures%s', $dryRun ? ' (dry run)' : ''));
        $io->text(sprintf('Marked captures without refunds: %d', $count));

        if ($dryRun) {
            $io->note('Dry run — no rows were changed.');

            return Command::SUCCESS;
        }

        $deleted = (int) $this->connection->executeStatement('DELETE c FROM `order_transaction_capture` c WHERE ' . $where);
        $this->logger->info('Tpay legacy capture migration: reverted', ['deleted' => $deleted]);
        $io->success(sprintf('Deleted captures: %d', $deleted));

        return Command::SUCCESS;
    }

    /**
     * @return list<string> binary payment method ids
     */
    private function loadTpayPaymentMethodIds(): array
    {
        // DBAL: ids-only lookup feeding the bulk backfill; payment_method is not versioned.
        return $this->connection->fetchFirstColumn(
            'SELECT /*+ MAX_EXECUTION_TIME(20000) */ id FROM `payment_method` WHERE handler_identifier IN (:handlers)',
            ['handlers' => self::TPAY_HANDLERS],
            ['handlers' => ArrayParameterType::STRING],
        );
    }

    private function loadCaptureCompletedStateId(): ?string
    {
        $id = $this->connection->fetchOne(
            'SELECT /*+ MAX_EXECUTION_TIME(20000) */ s.id
               FROM `state_machine_state` s
               JOIN `state_machine` m ON m.id = s.state_machine_id
              WHERE m.technical_name = :machine AND s.technical_name = :state
              LIMIT 1',
            ['machine' => OrderTransactionCaptureStates::STATE_MACHINE, 'state' => OrderTransactionCaptureStates::STATE_COMPLETED],
        );

        return $id === false ? null : (string) $id;
    }

    /**
     * @param list<string> $states
     *
     * @return list<string> binary state ids
     */
    private function loadTransactionStateIds(array $states): array
    {
        return $this->connection->fetchFirstColumn(
            'SELECT /*+ MAX_EXECUTION_TIME(20000) */ s.id
               FROM `state_machine_state` s
               JOIN `state_machine` m ON m.id = s.state_machine_id
              WHERE m.technical_name = :machine AND s.technical_name IN (:states)',
            ['machine' => OrderTransactionStates::STATE_MACHINE, 'states' => $states],
            ['states' => ArrayParameterType::STRING],
        );
    }

    /**
     * Per-state breakdown of all Tpay LIVE transactions in refund-relevant states,
     * including states that are not selected (so the operator sees what is skipped).
     *
     * @param list<string> $paymentMethodIds
     *
     * @return array<string, array{total: int, noGatewayId: int, withCapture: int, toCreate: int}>
     */
    private function collectStats(array $paymentMethodIds): array
    {
        // DBAL: conditional aggregate over JSON keys and capture existence; DAL would hydrate every transaction.
        $result = $this->connection->fetchAllAssociative(
            'SELECT /*+ MAX_EXECUTION_TIME(20000) */
                    s.technical_name AS state,
                    COUNT(*) AS total,
                    COALESCE(SUM(CASE WHEN ' . self::GATEWAY_ID_SET . ' THEN 0 ELSE 1 END), 0) AS noGatewayId,
                    COALESCE(SUM(NOT ' . self::NO_CAPTURE . '), 0) AS withCapture,
                    COALESCE(SUM(CASE WHEN ' . self::GATEWAY_ID_SET . ' AND ot.amount IS NOT NULL AND ' . self::NO_CAPTURE . ' THEN 1 ELSE 0 END), 0) AS toCreate
               FROM `order_transaction` ot
               JOIN `state_machine_state` s ON s.id = ot.state_id
              WHERE ot.version_id = :liveVersion
                AND ot.payment_method_id IN (:paymentMethodIds)
                AND s.technical_name IN (:states)
              GROUP BY s.technical_name',
            [
                'paymentMethodIds' => $paymentMethodIds,
                'liveVersion' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
                'states' => [...self::ALLOWED_STATES, OrderTransactionStates::STATE_PARTIALLY_PAID],
            ],
            [
                'paymentMethodIds' => ArrayParameterType::BINARY,
                'liveVersion' => ParameterType::BINARY,
                'states' => ArrayParameterType::STRING,
            ],
        );

        $stats = [];
        foreach ($result as $row) {
            $stats[(string) $row['state']] = [
                'total' => (int) $row['total'],
                'noGatewayId' => (int) $row['noGatewayId'],
                'withCapture' => (int) $row['withCapture'],
                'toCreate' => (int) $row['toCreate'],
            ];
        }

        return $stats;
    }

    /**
     * Keyset pagination over the primary key (no OFFSET).
     *
     * @param list<string> $paymentMethodIds
     * @param list<string> $stateIds
     *
     * @return list<array{id: string}>
     */
    private function fetchBatch(array $paymentMethodIds, array $stateIds, ?string $lastId, int $limit): array
    {
        if ($stateIds === []) {
            return [];
        }

        $params = [
            'paymentMethodIds' => $paymentMethodIds,
            'stateIds' => $stateIds,
            'liveVersion' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
        ];
        $types = [
            'paymentMethodIds' => ArrayParameterType::BINARY,
            'stateIds' => ArrayParameterType::BINARY,
            'liveVersion' => ParameterType::BINARY,
        ];

        $afterId = '';
        if ($lastId !== null) {
            $afterId = ' AND ot.id > :lastId';
            $params['lastId'] = $lastId;
            $types['lastId'] = ParameterType::BINARY;
        }

        // DBAL: keyset page of ids; $limit is an int validated in execute() (1..5000).
        /** @var list<array{id: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT /*+ MAX_EXECUTION_TIME(20000) */ ot.id
               FROM `order_transaction` ot
              WHERE ot.version_id = :liveVersion
                AND ot.payment_method_id IN (:paymentMethodIds)
                AND ot.state_id IN (:stateIds)
                AND ot.amount IS NOT NULL
                AND ' . self::GATEWAY_ID_SET . '
                AND ' . self::NO_CAPTURE . $afterId . '
              ORDER BY ot.id ASC
              LIMIT ' . $limit,
            $params,
            $types,
        );

        return $rows;
    }
}
