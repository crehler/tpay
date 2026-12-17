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
use Doctrine\DBAL\{ArrayParameterType, Connection, ParameterType};
use Psr\Log\LoggerInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

use function array_column;
use function array_map;
use function count;
use function sprintf;

/**
 * One-off, idempotent copy of the gateway transaction id written by the legacy
 * TpayShopwarePayment plugin (`tpay_shopware_payment_transaction_id`) into the key
 * read by CrehlerTpay / CrehlerPaymentBundle (`crehler_payment_gateway_id`: gateway
 * details, refunds, status reconciliation, notification fallback, admin refund module).
 *
 * Plain DBAL on purpose: this is a bulk backfill of a single JSON key on historical
 * rows; going through the DAL would fire entity-written events, indexers and flows
 * for thousands of old transactions. The legacy key is never removed, rows that
 * already have the new key are never touched, and only LIVE-version transactions
 * whose payment method uses a Tpay handler are migrated.
 */
#[AsCommand(
    name: 'crehler:tpay:migrate-legacy-transaction-ids',
    description: 'Copy legacy tpay_shopware_payment_transaction_id into crehler_payment_gateway_id on order transactions',
)]
final class MigrateLegacyTransactionIdsCommand extends Command
{
    public const LEGACY_TRANSACTION_ID = 'tpay_shopware_payment_transaction_id';

    private const TPAY_HANDLERS = [
        BankHandler::class,
        BlikHandler::class,
        CardHandler::class,
        TpayHandler::class,
    ];

    private const DEFAULT_BATCH_SIZE = 500;
    private const SAMPLE_SIZE = 3;

    // A key counts as "set" only when it holds a non-empty JSON string — the PHP readers
    // use `?? null`, so a JSON null is equivalent to a missing key.
    private const LEGACY_SET = "JSON_TYPE(JSON_EXTRACT(ot.custom_fields, '$.tpay_shopware_payment_transaction_id')) = 'STRING'"
        . " AND JSON_UNQUOTE(JSON_EXTRACT(ot.custom_fields, '$.tpay_shopware_payment_transaction_id')) <> ''";
    private const NEW_UNSET = "(JSON_EXTRACT(ot.custom_fields, '$.crehler_payment_gateway_id') IS NULL"
        . " OR JSON_TYPE(JSON_EXTRACT(ot.custom_fields, '$.crehler_payment_gateway_id')) = 'NULL')";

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
            ->addOption('batch-size', null, InputOption::VALUE_REQUIRED, 'Rows per batch (keyset pagination by id)', (string) self::DEFAULT_BATCH_SIZE);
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

        $paymentMethodIds = $this->loadTpayPaymentMethodIds();
        if ($paymentMethodIds === []) {
            $io->warning('No payment method with a Tpay handler found — nothing to migrate.');

            return Command::SUCCESS;
        }

        $stats = $this->collectStats($paymentMethodIds);
        $io->title(sprintf('Legacy Tpay transaction ids%s', $dryRun ? ' (dry run)' : ''));
        $io->definitionList(
            ['Tpay payment methods' => (string) count($paymentMethodIds)],
            ['LIVE transactions with legacy key (all methods)' => (string) $stats['legacyAll']],
            ['… of which Tpay methods' => (string) $stats['legacyTpay']],
            ['… skipped: non-Tpay payment method' => (string) ($stats['legacyAll'] - $stats['legacyTpay'])],
            ['… skipped: new key already set' => (string) $stats['alreadySet']],
            ['To migrate' => (string) $stats['toMigrate']],
        );

        if ($dryRun) {
            $sample = array_map(
                static fn (array $row): string => Uuid::fromBytesToHex($row['id']),
                $this->fetchBatch($paymentMethodIds, null, self::SAMPLE_SIZE),
            );
            $io->listing($sample === [] ? ['(none)'] : $sample);
            $io->note('Dry run — no rows were changed.');
            $this->logger->info('Tpay legacy transaction id migration: dry run', $stats + ['sample' => $sample]);

            return Command::SUCCESS;
        }

        $this->logger->info('Tpay legacy transaction id migration: started', $stats + ['batchSize' => $batchSize]);

        $migrated = 0;
        $lastId = null;
        $progress = $io->createProgressBar($stats['toMigrate']);

        while (($rows = $this->fetchBatch($paymentMethodIds, $lastId, $batchSize)) !== []) {
            $ids = array_column($rows, 'id');
            $lastId = $ids[count($ids) - 1];

            // DBAL: bulk JSON_SET on historical rows; DAL would fire written events, indexers and flows per transaction.
            $affected = (int) $this->connection->executeStatement(
                'UPDATE `order_transaction` ot
                    SET ot.custom_fields = JSON_SET(
                        ot.custom_fields,
                        \'$.' . PaymentCustomFields::GATEWAY_PAYMENT_ID . '\',
                        JSON_UNQUOTE(JSON_EXTRACT(ot.custom_fields, \'$.' . self::LEGACY_TRANSACTION_ID . '\'))
                    )
                  WHERE ot.id IN (:ids)
                    AND ot.version_id = :liveVersion
                    AND ot.payment_method_id IN (:paymentMethodIds)
                    AND ' . self::LEGACY_SET . '
                    AND ' . self::NEW_UNSET,
                ['ids' => $ids, 'liveVersion' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION), 'paymentMethodIds' => $paymentMethodIds],
                ['ids' => ArrayParameterType::BINARY, 'liveVersion' => ParameterType::BINARY, 'paymentMethodIds' => ArrayParameterType::BINARY],
            );

            $migrated += $affected;
            $progress->advance(count($ids));
            $this->logger->debug('Tpay legacy transaction id migration: batch done', [
                'batchRows' => count($ids),
                'updated' => $affected,
                'lastId' => Uuid::fromBytesToHex($lastId),
            ]);
        }

        $progress->finish();
        $io->newLine(2);

        $this->logger->info('Tpay legacy transaction id migration: finished', ['migrated' => $migrated]);
        $io->success(sprintf('Done. Transactions migrated: %d (legacy key kept).', $migrated));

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

    /**
     * @param list<string> $paymentMethodIds
     *
     * @return array{legacyAll: int, legacyTpay: int, alreadySet: int, toMigrate: int}
     */
    private function collectStats(array $paymentMethodIds): array
    {
        // DBAL: conditional aggregate over JSON keys; DAL would have to hydrate every transaction.
        $row = $this->connection->fetchAssociative(
            'SELECT /*+ MAX_EXECUTION_TIME(20000) */
                    COUNT(*) AS legacyAll,
                    COALESCE(SUM(ot.payment_method_id IN (:paymentMethodIds)), 0) AS legacyTpay,
                    COALESCE(SUM(ot.payment_method_id IN (:paymentMethodIds) AND NOT ' . self::NEW_UNSET . '), 0) AS alreadySet,
                    COALESCE(SUM(ot.payment_method_id IN (:paymentMethodIds) AND ' . self::NEW_UNSET . '), 0) AS toMigrate
               FROM `order_transaction` ot
              WHERE ot.version_id = :liveVersion
                AND ' . self::LEGACY_SET,
            [
                'paymentMethodIds' => $paymentMethodIds,
                'liveVersion' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            ],
            [
                'paymentMethodIds' => ArrayParameterType::BINARY,
                'liveVersion' => ParameterType::BINARY,
            ],
        ) ?: [];

        return [
            'legacyAll' => (int) ($row['legacyAll'] ?? 0),
            'legacyTpay' => (int) ($row['legacyTpay'] ?? 0),
            'alreadySet' => (int) ($row['alreadySet'] ?? 0),
            'toMigrate' => (int) ($row['toMigrate'] ?? 0),
        ];
    }

    /**
     * Keyset pagination over the primary key (no OFFSET).
     *
     * @param list<string> $paymentMethodIds
     *
     * @return list<array{id: string}>
     */
    private function fetchBatch(array $paymentMethodIds, ?string $lastId, int $limit): array
    {
        $params = [
            'paymentMethodIds' => $paymentMethodIds,
            'liveVersion' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
        ];
        $types = [
            'paymentMethodIds' => ArrayParameterType::BINARY,
            'liveVersion' => ParameterType::BINARY,
        ];

        $afterId = '';
        if ($lastId !== null) {
            $afterId = ' AND ot.id > :lastId';
            $params['lastId'] = $lastId;
            $types['lastId'] = ParameterType::BINARY;
        }

        // DBAL: keyset page of ids with JSON conditions; $limit is an int validated in execute() (1..5000).
        /** @var list<array{id: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT /*+ MAX_EXECUTION_TIME(20000) */ ot.id
               FROM `order_transaction` ot
              WHERE ot.version_id = :liveVersion
                AND ot.payment_method_id IN (:paymentMethodIds)
                AND ' . self::LEGACY_SET . '
                AND ' . self::NEW_UNSET . $afterId . '
              ORDER BY ot.id ASC
              LIMIT ' . $limit,
            $params,
            $types,
        );

        return $rows;
    }
}
