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
                    $sameDismissedIdentity = isset($params['batch_id'], $params['proposed_hash'])
                        && str_contains($sql, 'batch_id = :batch_id')
                        && str_contains($sql, "status = 'dismissed'")
                        && $row['status'] === 'dismissed'
                        && ($row['batch_id'] ?? null) === $params['batch_id']
                        && ($row['proposed_hash'] ?? null) === $params['proposed_hash'];
                    $sameApplied = isset($params['proposed_hash'])
                        && ($row['status'] === 'applied'
                            || str_contains($sql, "status IN ('dismissed', 'applied')"))
                        && $row['proposed_hash'] === $params['proposed_hash'];
                    if ($row['item_id'] === $params['item_id']
                        && $row['field_name'] === $params['field_name']
                        && ($baseDismissal || $sameDismissedIdentity || $sameApplied)) {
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
            if (str_starts_with($sql, 'DELETE FROM dexgrid_ai_proposals')) {
                $before = count($this->rows);
                $this->rows = array_values(array_filter(
                    $this->rows,
                    static fn ($row) => $row['status'] !== 'pending'
                        || $row['batch_id'] === $params['batch_id']
                        || $row['batch_id'] === ($params['preserved_batch_id'] ?? null)
                ));
                return $before - count($this->rows);
            }
            if (str_starts_with($sql, 'UPDATE dexgrid_ai_proposals')) {
                foreach ($this->rows as $index => $row) {
                    if ($row['id'] === $params['id'] && $row['status'] === 'pending') {
                        $updated = $row;
                        foreach ($params as $key => $value) {
                            if ($key !== 'id') {
                                $updated[$key] = $value;
                            }
                        }
                        foreach ($this->rows as $otherIndex => $other) {
                            if (
                                $otherIndex !== $index
                                && isset($updated['batch_id'], $updated['proposed_hash'])
                                && ($other['item_id'] ?? null) === $updated['item_id']
                                && ($other['field_name'] ?? null) === $updated['field_name']
                                && ($other['batch_id'] ?? null) === $updated['batch_id']
                                && ($other['proposed_hash'] ?? null) === $updated['proposed_hash']
                            ) {
                                throw new \RuntimeException('uniq_proposal_identity');
                            }
                        }
                        $this->rows[$index] = $updated;
                    }
                }
            }
            return 0;
        }

        public function insert(string $table, array $values, array $types = []): int
        {
            foreach ($this->rows as $row) {
                if (
                    isset($values['batch_id'], $values['proposed_hash'])
                    && ($row['item_id'] ?? null) === $values['item_id']
                    && ($row['field_name'] ?? null) === $values['field_name']
                    && ($row['batch_id'] ?? null) === $values['batch_id']
                    && ($row['proposed_hash'] ?? null) === $values['proposed_hash']
                ) {
                    throw new \RuntimeException('uniq_proposal_identity');
                }
            }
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

    check(
        ProposalStore::normHash("  Fundamentals \n\t  basics  ") === hash('sha256', 'Fundamentals basics'),
        'proposal hashes collapse internal whitespace before hashing'
    );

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

    $identityConnection = new FakeConnection();
    $identityConnection->rows = [
        [
            'id' => 43,
            'item_id' => 17,
            'field_name' => 'category',
            'status' => 'dismissed',
            'batch_id' => 'batch_same_identity',
            'base_hash' => ProposalStore::normHash('Fundamentos'),
            'proposed_hash' => ProposalStore::normHash('Nueva categoría'),
        ],
        [
            'id' => 44,
            'item_id' => 18,
            'field_name' => 'category',
            'status' => 'applied',
            'batch_id' => 'batch_applied',
            'base_hash' => ProposalStore::normHash('Fundamentos'),
            'proposed_hash' => ProposalStore::normHash('Categoría aplicada'),
        ],
        [
            'id' => 45,
            'item_id' => 17,
            'field_name' => 'category',
            'status' => 'pending',
            'batch_id' => 'batch_stale',
            'base_hash' => ProposalStore::normHash('Fundamentos anteriores'),
            'proposed_hash' => ProposalStore::normHash('Categoría pendiente'),
        ],
    ];
    $identityStore = new TestableProposalStore($identityConnection);
    try {
        $sameIdentity = $identityStore->importBatch([
            'schema_version' => 'dexpaths.proposals.v1',
            'batch_id' => 'batch_same_identity',
            'proposals' => [proposal('Fundamentos actualizados', 'Nueva categoría')],
        ], null, true);
    } catch (\Throwable $exception) {
        check(false, 'pruning import with changed base_hash cannot collide with dismissed identity: ' . $exception->getMessage());
        $sameIdentity = ['created' => -1, 'dismissed_unchanged' => -1, 'pruned_pending' => -1];
    }
    check($sameIdentity['created'] === 0, 'same dismissed proposal identity is not recreated in its batch');
    check($sameIdentity['dismissed_unchanged'] === 1, 'same identity remains dismissed when base_hash changes in the same batch');
    check($sameIdentity['pruned_pending'] === 1, 'unseen pending proposal is pruned without removing resolved rows');
    check(
        array_column($identityConnection->rows, 'status') === ['dismissed', 'applied'],
        'prune_unseen_pending retains dismissed and applied rows'
    );

    $protectedHumanConnection = new FakeConnection();
    $protectedHumanConnection->rows = [
        [
            'id' => 46,
            'item_id' => 18,
            'field_name' => 'category',
            'status' => 'pending',
            'batch_id' => 'dexprofiles_human_audit',
            'base_hash' => ProposalStore::normHash('Fundamentos'),
            'proposed_hash' => ProposalStore::normHash('Categoría curada'),
        ],
        [
            'id' => 47,
            'item_id' => 18,
            'field_name' => 'level',
            'status' => 'pending',
            'batch_id' => 'batch_old',
            'base_hash' => ProposalStore::normHash('Principiante'),
            'proposed_hash' => ProposalStore::normHash('Intermedio'),
        ],
    ];
    $protectedHumanStore = new TestableProposalStore($protectedHumanConnection);
    $protectedHumanResult = $protectedHumanStore->importBatch([
        'schema_version' => 'dexpaths.proposals.v1',
        'batch_id' => 'batch_prune_human',
        'proposals' => [proposal('Fundamentos', 'Nueva categoría')],
    ], null, true);
    check($protectedHumanResult['pruned_pending'] === 1, 'unseen external pending proposal is still pruned beside a protected human audit');
    check(
        count($protectedHumanConnection->rows) === 2
        && $protectedHumanConnection->rows[0]['batch_id'] === 'dexprofiles_human_audit'
        && $protectedHumanConnection->rows[0]['status'] === 'pending',
        'prune_unseen_pending removed a pending DexProfiles human audit'
    );

    $replacedHumanConnection = new FakeConnection();
    $replacedHumanConnection->rows[] = [
        'id' => 48,
        'item_id' => 17,
        'field_name' => 'category',
        'status' => 'pending',
        'batch_id' => 'dexprofiles_human_audit',
        'base_hash' => ProposalStore::normHash('Fundamentos'),
        'proposed_hash' => ProposalStore::normHash('Nueva categoría'),
        'proposed_value' => 'Nueva categoría',
        'rationale' => 'Rationale anterior',
    ];
    $replacedHumanStore = new TestableProposalStore($replacedHumanConnection);
    $incomingReplacement = proposal('Fundamentos', 'Nueva categoría');
    $incomingReplacement['rationale'] = 'Rationale actualizado';
    $replacedHumanResult = $replacedHumanStore->importBatch([
        'schema_version' => 'dexpaths.proposals.v1',
        'batch_id' => 'batch_replaces_human',
        'proposals' => [$incomingReplacement],
    ], null, true);
    check($replacedHumanResult['pruned_pending'] === 0, 'incoming DexPaths proposal is preserved without pruning human audit');
    check(
        count($replacedHumanConnection->rows) === 1
        && $replacedHumanConnection->rows[0]['batch_id'] === 'dexprofiles_human_audit'
        && $replacedHumanConnection->rows[0]['proposed_value'] === 'Nueva categoría'
        && $replacedHumanConnection->rows[0]['rationale'] === 'Rationale anterior',
        'matching incoming proposal replaced the existing human audit row'
    );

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
