<?php
namespace DexGrid\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

class ProposalStore
{
    public const SCHEMA_VERSION = 'dexpaths.proposals.v1';
    public const MAX_ITEMS = 3217;
    public const MAX_PROPOSALS = 12868;
    private const MAX_REFERENCED_ITEMS = self::MAX_ITEMS * 2;
    private const CATEGORY_VOCABULARY = 'Cursodex — Categorías';
    private const LEVELS = ['Principiante', 'Intermedio', 'Avanzado'];
    private const LIFECYCLE_ACTIONS = [
        'publish_ready',
        'replace_retired_cohort',
        'tombstone_closed',
        'unpublish_expired',
    ];
    private const CONTEXT_LIMITS = [
        'evidence_tier' => 80,
        'evidence_quote' => 1500,
        'syllabus_preview' => 3000,
        'teaches_preview' => 3000,
        'vendor_focus' => 160,
        'vendor_product' => 160,
    ];

    private Connection $connection;
    private bool $schemaReady = false;

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
    }

    public function ensureSchema(): void
    {
        if ($this->schemaReady) {
            return;
        }
        $exists = $this->connection->executeQuery(
            'SELECT 1 FROM information_schema.tables '
            . 'WHERE table_schema = DATABASE() AND table_name = :table_name',
            ['table_name' => 'dexgrid_ai_proposals']
        )->fetchOne();
        if (!$exists) {
            $this->connection->executeStatement(<<<'SQL'
CREATE TABLE IF NOT EXISTS dexgrid_ai_proposals (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    item_id INT UNSIGNED NOT NULL,
    proposal_kind ENUM('field', 'lifecycle') NOT NULL,
    field_name ENUM('category', 'level', 'description', 'lifecycle') NOT NULL,
    batch_id VARCHAR(128) NOT NULL,
    reason_code VARCHAR(64) NOT NULL,
    confidence ENUM('alta', 'media', 'baja') NOT NULL,
    current_value LONGTEXT NULL,
    base_hash CHAR(64) NOT NULL,
    proposed_value LONGTEXT NOT NULL,
    proposed_hash CHAR(64) NOT NULL,
    rationale TEXT NOT NULL,
    diff_ops_json LONGTEXT NOT NULL,
    analysis_context_json LONGTEXT NOT NULL,
    status ENUM('pending', 'applied', 'dismissed') NOT NULL DEFAULT 'pending',
    previous_applied_value LONGTEXT NULL,
    apply_group_id VARCHAR(128) NULL,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_proposal_identity (item_id, field_name, batch_id, proposed_hash),
    KEY idx_proposal_item_status (item_id, status),
    KEY idx_proposal_status_confidence (status, confidence),
    KEY idx_proposal_status_field (status, field_name)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB
SQL
            );
        }
        $this->schemaReady = true;
    }

    public function importBatch(
        array $batch,
        ?callable $authorizeItem = null,
        bool $pruneUnseenPending = false
    ): array
    {
        $this->ensureSchema();
        $normalized = $this->validateBatch($batch);
        usort(
            $normalized['proposals'],
            static fn ($left, $right) => [$left['item_id'], $left['field_name']]
                <=> [$right['item_id'], $right['field_name']]
        );
        $itemIds = array_column($normalized['proposals'], 'item_id');
        foreach ($normalized['proposals'] as $proposal) {
            if ($proposal['proposal_kind'] !== 'lifecycle' || $proposal['proposed_value'] !== 'replace_retired_cohort') {
                continue;
            }
            $context = self::decodeJsonField($proposal['analysis_context_json'], 'analysis_context_json');
            $oldId = $context['replaces_item_id'] ?? null;
            if (is_int($oldId) && $oldId > 0) {
                $itemIds[] = $oldId;
            }
        }
        $itemIds = array_values(array_unique($itemIds));
        $this->validateCourseItems($itemIds);
        if ($authorizeItem !== null) {
            foreach ($itemIds as $itemId) {
                if (!$authorizeItem($itemId)) {
                    throw new \DomainException('Proposal item edit permission denied.');
                }
            }
        }

        $created = 0;
        $updated = 0;
        $dismissed = 0;
        $prunedPending = 0;
        $now = $this->now();
        $this->connection->beginTransaction();
        try {
            foreach ($normalized['proposals'] as $proposal) {
                if ($normalized['batch_id'] !== 'dexprofiles_human_audit') {
                    $humanPendingId = $this->connection->executeQuery(
                        "SELECT id FROM dexgrid_ai_proposals "
                        . "WHERE item_id = :item_id AND field_name = :field_name "
                        . "AND batch_id = 'dexprofiles_human_audit' AND status = 'pending' "
                        . "LIMIT 1 FOR UPDATE",
                        [
                            'item_id' => $proposal['item_id'],
                            'field_name' => $proposal['field_name'],
                        ]
                    )->fetchOne();
                    if ($humanPendingId !== false) {
                        $dismissed++;
                        continue;
                    }
                }
                $appliedId = $this->connection->executeQuery(
                    "SELECT id FROM dexgrid_ai_proposals "
                    . "WHERE item_id = :item_id AND field_name = :field_name "
                    . "AND proposed_hash = :proposed_hash AND status = 'applied' "
                    . "LIMIT 1 FOR UPDATE",
                    [
                        'item_id' => $proposal['item_id'],
                        'field_name' => $proposal['field_name'],
                        'proposed_hash' => $proposal['proposed_hash'],
                    ]
                )->fetchOne();
                $dismissedId = $this->connection->executeQuery(
                    "SELECT id FROM dexgrid_ai_proposals "
                    . "WHERE item_id = :item_id AND field_name = :field_name "
                    . "AND base_hash = :base_hash AND status = 'dismissed' "
                    . "LIMIT 1 FOR UPDATE",
                    [
                        'item_id' => $proposal['item_id'],
                        'field_name' => $proposal['field_name'],
                        'base_hash' => $proposal['base_hash'],
                    ]
                )->fetchOne();
                $dismissedIdentityId = $this->connection->executeQuery(
                    "SELECT id FROM dexgrid_ai_proposals "
                    . "WHERE item_id = :item_id AND field_name = :field_name "
                    . "AND batch_id = :batch_id AND proposed_hash = :proposed_hash "
                    . "AND status = 'dismissed' LIMIT 1 FOR UPDATE",
                    [
                        'item_id' => $proposal['item_id'],
                        'field_name' => $proposal['field_name'],
                        'batch_id' => $proposal['batch_id'],
                        'proposed_hash' => $proposal['proposed_hash'],
                    ]
                )->fetchOne();
                if ($appliedId !== false || $dismissedId !== false || $dismissedIdentityId !== false) {
                    $dismissed++;
                    continue;
                }

                $pendingId = $this->connection->executeQuery(
                    "SELECT id FROM dexgrid_ai_proposals "
                    . "WHERE item_id = :item_id AND field_name = :field_name "
                    . "AND status = 'pending' ORDER BY updated_at DESC, id DESC LIMIT 1 FOR UPDATE",
                    [
                        'item_id' => $proposal['item_id'],
                        'field_name' => $proposal['field_name'],
                    ]
                )->fetchOne();
                $values = $proposal + ['updated_at' => $now];
                if ($pendingId !== false) {
                    $this->connection->executeStatement(
                        "UPDATE dexgrid_ai_proposals SET "
                        . "proposal_kind=:proposal_kind, batch_id=:batch_id, reason_code=:reason_code, "
                        . "confidence=:confidence, current_value=:current_value, base_hash=:base_hash, "
                        . "proposed_value=:proposed_value, proposed_hash=:proposed_hash, rationale=:rationale, "
                        . "diff_ops_json=:diff_ops_json, analysis_context_json=:analysis_context_json, "
                        . "previous_applied_value=NULL, apply_group_id=NULL, updated_at=:updated_at "
                        . "WHERE id=:id AND status='pending'",
                        $values + ['id' => (int) $pendingId]
                    );
                    $updated++;
                    continue;
                }

                $this->connection->insert('dexgrid_ai_proposals', $values + [
                    'status' => 'pending',
                    'previous_applied_value' => null,
                    'apply_group_id' => null,
                    'created_at' => $now,
                ]);
                $created++;
            }
            if ($pruneUnseenPending) {
                $prunedPending = $this->connection->executeStatement(
                    "DELETE FROM dexgrid_ai_proposals "
                    . "WHERE status = 'pending' AND batch_id <> :batch_id "
                    . "AND batch_id <> :preserved_batch_id",
                    [
                        'batch_id' => $normalized['batch_id'],
                        'preserved_batch_id' => 'dexprofiles_human_audit',
                    ],
                    [
                        'batch_id' => ParameterType::STRING,
                        'preserved_batch_id' => ParameterType::STRING,
                    ]
                );
            }
            $this->connection->commit();
        } catch (\Throwable $exception) {
            if ($this->connection->getTransactionNestingLevel() > 0) {
                $this->connection->rollBack();
            }
            throw $exception;
        }
        return [
            'batch_id' => $normalized['batch_id'],
            'created' => $created,
            'updated' => $updated,
            'dismissed_unchanged' => $dismissed,
            'pruned_pending' => $prunedPending,
        ];
    }

    public function forItems(array $itemIds): array
    {
        $this->ensureSchema();
        if (!$itemIds) {
            return [];
        }
        $itemIds = array_values(array_unique(array_map('intval', $itemIds)));
        if (count($itemIds) > 250) {
            throw new \InvalidArgumentException('Too many item IDs.');
        }
        [$placeholders, $params, $types] = $this->integerParameters($itemIds, 'proposal_item');
        $rows = $this->connection->executeQuery(
            "SELECT id, item_id, proposal_kind, field_name, batch_id, reason_code, confidence, "
            . "current_value, base_hash, proposed_value, proposed_hash, rationale, diff_ops_json, "
            . "analysis_context_json, status, previous_applied_value, apply_group_id, created_at, updated_at "
            . "FROM dexgrid_ai_proposals WHERE item_id IN (" . implode(', ', $placeholders) . ") "
            . "AND status IN ('pending', 'applied') ORDER BY id",
            $params,
            $types
        )->fetchAllAssociative();
        return $rows;
    }

    public function dismiss(array $proposalIds): int
    {
        $this->ensureSchema();
        $ids = $this->validatedIds($proposalIds, self::MAX_PROPOSALS);
        if (!$ids) {
            return 0;
        }
        [$placeholders, $params, $types] = $this->integerParameters($ids, 'proposal_id');
        return $this->connection->executeStatement(
            "UPDATE dexgrid_ai_proposals SET status='dismissed', updated_at=:updated_at "
            . "WHERE status='pending' AND id IN (" . implode(', ', $placeholders) . ")",
            $params + ['updated_at' => $this->now()],
            $types
        );
    }

    public function find(int $proposalId): ?array
    {
        $this->ensureSchema();
        $row = $this->connection->executeQuery(
            'SELECT * FROM dexgrid_ai_proposals WHERE id=:id',
            ['id' => $proposalId],
            ['id' => ParameterType::INTEGER]
        )->fetchAssociative();
        return $row ?: null;
    }

    public function findMany(array $proposalIds): array
    {
        $this->ensureSchema();
        $ids = $this->validatedIds($proposalIds, self::MAX_PROPOSALS);
        if (!$ids) {
            return [];
        }
        [$placeholders, $params, $types] = $this->integerParameters($ids, 'proposal_id');
        $rows = $this->connection->executeQuery(
            'SELECT * FROM dexgrid_ai_proposals WHERE id IN (' . implode(', ', $placeholders) . ')',
            $params,
            $types
        )->fetchAllAssociative();
        $proposals = [];
        foreach ($rows as $row) {
            $proposals[(int) $row['id']] = $row;
        }
        return $proposals;
    }

    public function markPrepared(int $proposalId, ?string $previousValue): void
    {
        $this->connection->executeStatement(
            "UPDATE dexgrid_ai_proposals SET previous_applied_value=:previous_value, updated_at=:updated_at "
            . "WHERE id=:id AND status='pending'",
            [
                'previous_value' => $previousValue,
                'updated_at' => $this->now(),
                'id' => $proposalId,
            ],
            ['id' => ParameterType::INTEGER]
        );
    }

    public function markApplied(int $proposalId, ?string $previousValue, string $applyGroupId): void
    {
        $this->connection->executeStatement(
            "UPDATE dexgrid_ai_proposals SET status='applied', previous_applied_value=:previous_value, "
            . "apply_group_id=:apply_group_id, updated_at=:updated_at "
            . "WHERE id=:id AND status='pending'",
            [
                'previous_value' => $previousValue,
                'apply_group_id' => $applyGroupId,
                'updated_at' => $this->now(),
                'id' => $proposalId,
            ],
            ['id' => ParameterType::INTEGER]
        );
    }

    public function markResolved(int $proposalId): void
    {
        $this->connection->executeStatement(
            "UPDATE dexgrid_ai_proposals SET status='applied', previous_applied_value=NULL, "
            . "apply_group_id=NULL, updated_at=:updated_at WHERE id=:id AND status='pending'",
            ['updated_at' => $this->now(), 'id' => $proposalId],
            ['id' => ParameterType::INTEGER]
        );
    }

    public function markGroupUndone(string $applyGroupId): int
    {
        return $this->connection->executeStatement(
            "UPDATE dexgrid_ai_proposals SET status='dismissed', updated_at=:updated_at "
            . "WHERE apply_group_id=:apply_group_id AND status='applied'",
            ['updated_at' => $this->now(), 'apply_group_id' => $applyGroupId]
        );
    }

    public static function normHash($value): string
    {
        return hash('sha256', preg_replace('/\s+/', ' ', trim((string) ($value ?? ''))));
    }

    public static function isStale(array $proposal, $currentValue): bool
    {
        return !hash_equals((string) $proposal['base_hash'], self::normHash($currentValue));
    }

    public static function decodeJsonField(string $value, string $field): array
    {
        try {
            $decoded = json_decode($value, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \RuntimeException('Stored proposal ' . $field . ' is invalid.', 0, $exception);
        }
        if (!is_array($decoded)) {
            throw new \RuntimeException('Stored proposal ' . $field . ' is invalid.');
        }
        return $decoded;
    }

    private function validateBatch(array $batch): array
    {
        if (
            array_diff(array_keys($batch), ['schema_version', 'batch_id', 'proposals'])
            || ($batch['schema_version'] ?? null) !== self::SCHEMA_VERSION
            || !is_string($batch['batch_id'] ?? null)
            || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $batch['batch_id'])
            || !is_array($batch['proposals'] ?? null)
            || !array_is_list($batch['proposals'])
            || count($batch['proposals']) < 1
            || count($batch['proposals']) > self::MAX_PROPOSALS
        ) {
            throw new \InvalidArgumentException('Invalid ProposalBatch v1 envelope.');
        }

        $categories = $this->categoryTerms();
        $proposals = [];
        $identities = [];
        foreach ($batch['proposals'] as $proposal) {
            if (!is_array($proposal) || array_is_list($proposal)) {
                throw new \InvalidArgumentException('Invalid proposal entry.');
            }
            $allowed = [
                'item_id', 'proposal_kind', 'field_name', 'reason_code', 'confidence',
                'current_value', 'base_hash', 'proposed_value', 'proposed_hash',
                'rationale', 'diff_ops', 'diff_ops_json', 'analysis_context',
                'analysis_context_json',
            ];
            if (array_diff(array_keys($proposal), $allowed)) {
                throw new \InvalidArgumentException('Unknown proposal field.');
            }
            if (
                isset($proposal['diff_ops'], $proposal['diff_ops_json'])
                || isset($proposal['analysis_context'], $proposal['analysis_context_json'])
            ) {
                throw new \InvalidArgumentException('Duplicate proposal JSON field.');
            }

            $itemId = $proposal['item_id'] ?? null;
            $kind = $proposal['proposal_kind'] ?? null;
            $field = $proposal['field_name'] ?? null;
            $reasonCode = $proposal['reason_code'] ?? null;
            $confidence = $proposal['confidence'] ?? null;
            $currentValue = $proposal['current_value'] ?? null;
            $proposedValue = $proposal['proposed_value'] ?? null;
            if (
                !is_int($itemId) || $itemId < 1 || $itemId > 2147483647
                || !is_string($kind) || !in_array($kind, ['field', 'lifecycle'], true)
                || !is_string($field)
                || !is_string($reasonCode)
                || !preg_match('/\A[a-z][a-z0-9_.-]{0,63}\z/', $reasonCode)
                || !is_string($confidence) || !in_array($confidence, ['alta', 'media', 'baja'], true)
                || !array_key_exists('current_value', $proposal)
                || !array_key_exists('proposed_value', $proposal)
                || !(is_string($currentValue) || $currentValue === null)
                || !is_string($proposedValue)
                || !mb_check_encoding((string) ($currentValue ?? ''), 'UTF-8')
                || !mb_check_encoding($proposedValue, 'UTF-8')
                || mb_strlen((string) ($currentValue ?? '')) > 50000
                || mb_strlen($proposedValue) > 50000
            ) {
                throw new \InvalidArgumentException('Invalid proposal values.');
            }

            if (
                ($kind === 'field' && !in_array($field, ['category', 'level', 'description'], true))
                || ($kind === 'lifecycle' && $field !== 'lifecycle')
            ) {
                throw new \InvalidArgumentException('Invalid proposal kind or field.');
            }
            if (
                ($field === 'category' && !in_array($proposedValue, $categories, true))
                || ($field === 'level' && !in_array($proposedValue, self::LEVELS, true))
                || ($field === 'lifecycle' && !in_array($proposedValue, self::LIFECYCLE_ACTIONS, true))
            ) {
                throw new \InvalidArgumentException('Proposal value is outside the canonical vocabulary.');
            }

            $baseHash = $proposal['base_hash'] ?? null;
            $proposedHash = $proposal['proposed_hash'] ?? null;
            if (
                !is_string($baseHash) || !preg_match('/\A[a-f0-9]{64}\z/', $baseHash)
                || !hash_equals(self::normHash($currentValue), $baseHash)
                || !is_string($proposedHash) || !preg_match('/\A[a-f0-9]{64}\z/', $proposedHash)
                || !hash_equals(self::normHash($proposedValue), $proposedHash)
            ) {
                throw new \InvalidArgumentException('Proposal hashes do not match their values.');
            }

            $identity = $itemId . ':' . $field;
            if (isset($identities[$identity])) {
                throw new \InvalidArgumentException('Duplicate item and field in ProposalBatch.');
            }
            $identities[$identity] = true;

            $rationale = $proposal['rationale'] ?? '';
            if (
                !is_string($rationale) || !mb_check_encoding($rationale, 'UTF-8')
                || mb_strlen($rationale) > 2000
            ) {
                throw new \InvalidArgumentException('Invalid proposal rationale.');
            }

            $diff = $this->decodeInputArray(
                $proposal['diff_ops'] ?? $proposal['diff_ops_json'] ?? [],
                'diff_ops'
            );
            $this->validateDiff($diff);
            $context = $this->decodeInputArray(
                $proposal['analysis_context'] ?? $proposal['analysis_context_json'] ?? [],
                'analysis_context'
            );
            $context = $this->validateContext($context);
            if (
                $kind === 'lifecycle' && $proposedValue === 'replace_retired_cohort'
                && (
                    !is_int($context['replaces_item_id'] ?? null)
                    || $context['replaces_item_id'] === $itemId
                )
            ) {
                throw new \InvalidArgumentException('Replacement proposal requires a different course item.');
            }
            $proposals[] = [
                'item_id' => $itemId,
                'proposal_kind' => $kind,
                'field_name' => $field,
                'batch_id' => $batch['batch_id'],
                'reason_code' => $reasonCode,
                'confidence' => $confidence,
                'current_value' => $currentValue,
                'base_hash' => $baseHash,
                'proposed_value' => $proposedValue,
                'proposed_hash' => $proposedHash,
                'rationale' => $rationale,
                'diff_ops_json' => json_encode($diff, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'analysis_context_json' => json_encode($context, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ];
        }

        $itemIds = array_values(array_unique(array_column($proposals, 'item_id')));
        if (count($itemIds) > self::MAX_ITEMS) {
            throw new \InvalidArgumentException('ProposalBatch has too many items.');
        }
        return ['batch_id' => $batch['batch_id'], 'proposals' => $proposals];
    }

    private function decodeInputArray($value, string $field): array
    {
        if (is_string($value)) {
            try {
                $value = json_decode($value, true, 32, JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                throw new \InvalidArgumentException('Invalid ' . $field . ' JSON.');
            }
        }
        if (!is_array($value) || ($value && array_is_list($value) && $field === 'analysis_context')) {
            if ($value === [] && $field === 'analysis_context') {
                return [];
            }
            if ($value === [] && $field === 'diff_ops') {
                return [];
            }
            throw new \InvalidArgumentException('Invalid ' . $field . ' structure.');
        }
        return $value;
    }

    private function validateDiff(array $diff): void
    {
        if (!array_is_list($diff) || count($diff) > 200) {
            throw new \InvalidArgumentException('Invalid proposal diff.');
        }
        foreach ($diff as $operation) {
            if (!is_array($operation) || array_is_list($operation)) {
                throw new \InvalidArgumentException('Invalid proposal diff operation.');
            }
            $allowed = ['op', 'type', 'text', 'old', 'new'];
            if (array_diff(array_keys($operation), $allowed)) {
                throw new \InvalidArgumentException('Unknown proposal diff operation field.');
            }
            $op = $operation['op'] ?? $operation['type'] ?? 'equal';
            if (!is_string($op) || !in_array($op, ['insert', 'delete', 'replace', 'equal', 'added', 'removed', 'unchanged'], true)) {
                throw new \InvalidArgumentException('Invalid proposal diff operation type.');
            }
            foreach (['text', 'old', 'new'] as $key) {
                if (
                    isset($operation[$key])
                    && (!is_string($operation[$key]) || !mb_check_encoding($operation[$key], 'UTF-8')
                    || mb_strlen($operation[$key]) > 2000)
                ) {
                    throw new \InvalidArgumentException('Invalid proposal diff text.');
                }
            }
        }
    }

    private function validateContext(array $context): array
    {
        $allowed = array_merge(array_keys(self::CONTEXT_LIMITS), [
            'enrollment_open', 'expiration_date', 'replaces_item_id',
        ]);
        if (array_diff(array_keys($context), $allowed)) {
            throw new \InvalidArgumentException('Unknown analysis context field.');
        }
        $normalized = [];
        foreach (self::CONTEXT_LIMITS as $field => $limit) {
            $value = $context[$field] ?? null;
            if ($value !== null && (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $limit)) {
                throw new \InvalidArgumentException('Invalid analysis context text.');
            }
            if ($value !== null) {
                $normalized[$field] = $value;
            }
        }
        $enrollmentOpen = $context['enrollment_open'] ?? null;
        if ($enrollmentOpen !== null && !is_bool($enrollmentOpen)) {
            throw new \InvalidArgumentException('Invalid enrollment state.');
        }
        if (array_key_exists('enrollment_open', $context)) {
            $normalized['enrollment_open'] = $enrollmentOpen;
        }

        $expirationDate = $context['expiration_date'] ?? null;
        if ($expirationDate !== null) {
            $date = is_string($expirationDate)
                ? \DateTimeImmutable::createFromFormat('!Y-m-d', $expirationDate)
                : false;
            if (!$date || $date->format('Y-m-d') !== $expirationDate) {
                throw new \InvalidArgumentException('Invalid expiration date.');
            }
            $normalized['expiration_date'] = $expirationDate;
        }
        $replacesItemId = $context['replaces_item_id'] ?? null;
        if (
            $replacesItemId !== null
            && (!is_int($replacesItemId) || $replacesItemId < 1 || $replacesItemId > 2147483647)
        ) {
            throw new \InvalidArgumentException('Invalid replacement item ID.');
        }
        if (array_key_exists('replaces_item_id', $context)) {
            $normalized['replaces_item_id'] = $replacesItemId;
        }
        return $normalized;
    }

    private function categoryTerms(): array
    {
        $rows = $this->connection->executeQuery(
            'SELECT terms FROM custom_vocab WHERE label=:label',
            ['label' => self::CATEGORY_VOCABULARY]
        )->fetchAllAssociative();
        if (count($rows) !== 1) {
            throw new \RuntimeException('Canonical category vocabulary is unavailable or ambiguous.');
        }
        try {
            $terms = json_decode((string) $rows[0]['terms'], true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \RuntimeException('Canonical category vocabulary is invalid.', 0, $exception);
        }
        if (!is_array($terms) || !array_is_list($terms)) {
            throw new \RuntimeException('Canonical category vocabulary is invalid.');
        }
        foreach ($terms as $term) {
            if (!is_string($term) || trim($term) === '') {
                throw new \RuntimeException('Canonical category vocabulary is invalid.');
            }
        }
        if (count($terms) !== count(array_unique($terms))) {
            throw new \RuntimeException('Canonical category vocabulary is invalid.');
        }
        return $terms;
    }

    private function validateCourseItems(array $itemIds): void
    {
        $itemIds = array_values(array_unique(array_map('intval', $itemIds)));
        if (!$itemIds || count($itemIds) > self::MAX_REFERENCED_ITEMS) {
            throw new \InvalidArgumentException('Invalid proposal item set.');
        }
        $classRows = $this->connection->executeQuery(
            "SELECT rc.id FROM resource_class rc "
            . "INNER JOIN vocabulary v ON v.id=rc.vocabulary_id "
            . "WHERE CONCAT(v.prefix, ':', rc.local_name)='schema:Course'"
        )->fetchFirstColumn();
        if (count($classRows) !== 1) {
            throw new \RuntimeException('Course resource class is unavailable or ambiguous.');
        }
        [$placeholders, $params, $types] = $this->integerParameters($itemIds, 'course_id');
        $params['course_class_id'] = (int) $classRows[0];
        $types['course_class_id'] = ParameterType::INTEGER;
        $found = $this->connection->executeQuery(
            "SELECT id FROM resource WHERE resource_type=:item_type "
            . "AND resource_class_id=:course_class_id AND id IN (" . implode(', ', $placeholders) . ')',
            $params + ['item_type' => 'Omeka\\Entity\\Item'],
            $types + ['item_type' => ParameterType::STRING]
        )->fetchFirstColumn();
        if (count($found) !== count($itemIds)) {
            throw new \InvalidArgumentException('Proposal references an unavailable course item.');
        }
    }

    private function validatedIds(array $ids, int $maximum): array
    {
        if (count($ids) > $maximum) {
            throw new \InvalidArgumentException('Too many proposal IDs.');
        }
        foreach ($ids as $id) {
            if (!is_int($id) || $id < 1 || $id > 2147483647) {
                throw new \InvalidArgumentException('Invalid proposal ID.');
            }
        }
        return array_values(array_unique($ids));
    }

    private function integerParameters(array $values, string $prefix): array
    {
        $placeholders = [];
        $params = [];
        $types = [];
        foreach ($values as $index => $value) {
            $key = $prefix . '_' . $index;
            $placeholders[] = ':' . $key;
            $params[$key] = (int) $value;
            $types[$key] = ParameterType::INTEGER;
        }
        return [$placeholders, $params, $types];
    }

    private function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
    }
}
