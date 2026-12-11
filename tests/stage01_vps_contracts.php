<?php
declare(strict_types=1);

namespace Doctrine\DBAL {
    class Connection
    {
    }

    final class ParameterType
    {
        public const INTEGER = 1;
        public const STRING = 2;
    }
}

namespace {
    require_once __DIR__ . '/../src/Service/ProposalStore.php';
    $policyPath = __DIR__ . '/../src/Service/LifecyclePolicy.php';
    if (is_file($policyPath)) {
        require_once $policyPath;
    }

    use DexGrid\Service\LifecyclePolicy;
    use DexGrid\Service\ProposalStore;
    use Doctrine\DBAL\Connection;

    final class FakeResult
    {
        public function __construct(private array $rows = [])
        {
        }

        public function fetchOne(): mixed
        {
            if (!$this->rows) {
                return false;
            }
            $row = reset($this->rows);
            return is_array($row) ? reset($row) : $row;
        }

        public function fetchFirstColumn(): array
        {
            return array_map(static fn ($row) => is_array($row) ? reset($row) : $row, $this->rows);
        }

        public function fetchAllAssociative(): array
        {
            return $this->rows;
        }
    }

    final class FakeConnection extends Connection
    {
        public array $rows = [];
        public array $activeItemLists = [];
        public array $queries = [];
        private int $depth = 0;

        public function executeQuery(string $sql, array $params = [], array $types = []): FakeResult
        {
            $this->queries[] = [$sql, $params];
            if (str_contains($sql, 'idx_property_value_resource')) {
                $ids = array_filter($params, 'is_int');
                $rows = array_values(array_filter(
                    $this->activeItemLists,
                    static fn ($row) => in_array((int) $row['item_id'], $ids, true)
                ));
                return new FakeResult($rows);
            }
            if (str_contains($sql, 'custom_vocab')) {
                return new FakeResult([['terms' => '["Nueva categoría"]']]);
            }
            if (str_contains($sql, 'dexgrid_ai_proposals')) {
                if (str_contains($sql, "status = 'pending'")) {
                    foreach ($this->rows as $row) {
                        if ($row['item_id'] === $params['item_id']
                            && $row['field_name'] === $params['field_name']
                            && $row['status'] === 'pending') {
                            return new FakeResult([['id' => $row['id']]]);
                        }
                    }
                    return new FakeResult();
                }
                foreach ($this->rows as $row) {
                    $baseDismissal = isset($params['base_hash'])
                        && str_contains($sql, "status = 'dismissed'")
                        && $row['status'] === 'dismissed'
                        && $row['base_hash'] === $params['base_hash'];
                    $sameApplied = isset($params['proposed_hash'])
                        && ($row['status'] === 'applied'
                            || str_contains($sql, "status IN ('dismissed', 'applied')"))
                        && $row['proposed_hash'] === $params['proposed_hash'];
                    if ($row['item_id'] === $params['item_id']
                        && $row['field_name'] === $params['field_name']
                        && ($baseDismissal || $sameApplied)) {
                        return new FakeResult([['id' => $row['id']]]);
                    }
                }
                return new FakeResult();
            }
            if (str_contains($sql, 'resource')) {
                return new FakeResult([['id' => 17]]);
            }
            throw new \RuntimeException('Unexpected simulated query.');
        }

        public function executeStatement(string $sql, array $params = [], array $types = []): int
        {
            if (str_starts_with($sql, 'UPDATE dexgrid_ai_proposals')) {
                foreach ($this->rows as &$row) {
                    if ($row['id'] === $params['id'] && $row['status'] === 'pending') {
                        foreach ($params as $key => $value) {
                            if (array_key_exists($key, $row)) {
                                $row[$key] = $value;
                            }
                        }
                    }
                }
                unset($row);
            }
            return 0;
        }

        public function insert(string $table, array $values, array $types = []): int
        {
            $values['id'] = count($this->rows) + 1;
            $this->rows[] = $values;
            return 1;
        }

        public function beginTransaction(): void
        {
            $this->depth++;
        }

        public function commit(): void
        {
            $this->depth--;
        }

        public function rollBack(): void
        {
            $this->depth--;
        }

        public function getTransactionNestingLevel(): int
        {
            return $this->depth;
        }
    }

    final class TestableProposalStore extends ProposalStore
    {
        public function ensureSchema(): void
        {
        }
    }

    function proposal(string $current, string $proposed): array
    {
        return [
            'item_id' => 17,
            'proposal_kind' => 'field',
            'field_name' => 'category',
            'reason_code' => 'test_case',
            'confidence' => 'alta',
            'current_value' => $current,
            'base_hash' => ProposalStore::normHash($current),
            'proposed_value' => $proposed,
            'proposed_hash' => ProposalStore::normHash($proposed),
            'rationale' => 'Isolated regression test',
            'diff_ops' => [],
            'analysis_context' => [],
        ];
    }

    $failures = 0;
    function check(bool $condition, string $message): void
    {
        global $failures;
        if (!$condition) {
            $failures++;
            fwrite(STDERR, "FAIL: {$message}\n");
            return;
        }
        fwrite(STDOUT, "PASS: {$message}\n");
    }

    $connection = new FakeConnection();
    $connection->rows[] = [
        'id' => 41,
        'item_id' => 17,
        'field_name' => 'category',
        'status' => 'dismissed',
        'base_hash' => ProposalStore::normHash('Fundamentos'),
        'proposed_hash' => ProposalStore::normHash('Categoría anterior'),
    ];
    $store = new TestableProposalStore($connection);
    $sameBase = $store->importBatch([
        'schema_version' => 'dexpaths.proposals.v1',
        'batch_id' => 'batch_new',
        'proposals' => [proposal('Fundamentos', 'Nueva categoría')],
    ]);
    check($sameBase['created'] === 0, 'same dismissed base_hash is not re-created as pending');
    check(count($connection->rows) === 1, 'same-base dismissal row remains the only row');

    $changedConnection = new FakeConnection();
    $changedConnection->rows[] = [
        'id' => 42,
        'item_id' => 17,
        'field_name' => 'category',
        'status' => 'dismissed',
        'base_hash' => ProposalStore::normHash('Fundamentos'),
        'proposed_hash' => ProposalStore::normHash('Categoría anterior'),
    ];
    $changedStore = new TestableProposalStore($changedConnection);
    $changedBase = $changedStore->importBatch([
        'schema_version' => 'dexpaths.proposals.v1',
        'batch_id' => 'batch_changed_base',
        'proposals' => [proposal('Fundamentos actualizados', 'Nueva categoría')],
    ]);
    check($changedBase['created'] === 1, 'changed base_hash allows a fresh pending proposal');
    check(end($changedConnection->rows)['status'] === 'pending', 'fresh changed-base proposal is pending');

    if (!class_exists(LifecyclePolicy::class)) {
        check(false, 'LifecyclePolicy guards active public ItemLists and retired state');
    } else {
        $connection = new FakeConnection();
        $connection->activeItemLists = [[
            'item_id' => 17,
            'itemlist_id' => 88,
            'title' => 'Ruta pública de prueba',
        ]];
        $changes = [[
            'item_id' => 17,
            'action' => 'update',
            'fields' => ['is_public' => false],
        ]];
        $conflicts = LifecyclePolicy::publicItemListConflicts(
            $connection,
            $changes,
            522,
            [817, 953],
            false
        );
        check(($conflicts[17][0]['title'] ?? null) === 'Ruta pública de prueba', 'public ItemList blocks private transition with route details');
        check(LifecyclePolicy::publicItemListConflicts($connection, $changes, 522, [817, 953], true) === [], 'explicit override permits private transition');
        $connection->activeItemLists = [];
        check(LifecyclePolicy::publicItemListConflicts($connection, $changes, 522, [817, 953], false) === [], 'private transition outside active ItemList is allowed');

        $retired = [['status' => 'applied', 'field_name' => 'lifecycle', 'proposed_value' => 'unpublish_expired']];
        $draft = [['status' => 'pending', 'field_name' => 'lifecycle', 'proposed_value' => 'tombstone_closed']];
        check(LifecyclePolicy::isPrivateRetired(false, $retired), 'applied lifecycle proposal classifies private course as retired');
        check(!LifecyclePolicy::isPrivateRetired(false, $draft), 'pending lifecycle proposal does not classify private draft as retired');
        check(!LifecyclePolicy::isPrivateRetired(true, $retired), 'public course is not classified as private retired');
        $condition = LifecyclePolicy::privateRetiredCondition();
        check(str_contains($condition, "status = 'applied'") && str_contains($condition, "field_name = 'lifecycle'")
            && str_contains($condition, "'unpublish_expired', 'tombstone_closed'"), 'retired filter uses applied lifecycle proposals only');

        $marker = LifecyclePolicy::tombstoneClosedChange(17);
        check($marker === [
            'item_id' => 17,
            'action' => 'update',
            'fields' => ['is_public' => false],
            'lifecycle_action' => 'tombstone_closed',
        ], 'tombstone_closed maps to private update plus Runner tombstone marker');
    }

    exit($failures === 0 ? 0 : 1);
}
