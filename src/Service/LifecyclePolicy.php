<?php
declare(strict_types=1);

namespace DexGrid\Service;

use Doctrine\DBAL\Connection;

final class LifecyclePolicy
{
    private const MAX_ITEMS = 50000;
    private const QUERY_CHUNK_SIZE = 400;
    private const RETIRED_ACTIONS = ['unpublish_expired', 'tombstone_closed'];

    public static function privateTransitionItemIds(array $changes): array
    {
        $ids = [];
        foreach ($changes as $change) {
            if (!is_array($change)) {
                continue;
            }
            $action = $change['action'] ?? 'update';
            $fields = $change['fields'] ?? [];
            $makesPrivate = $action === 'delete'
                || ($action === 'update' && is_array($fields) && ($fields['is_public'] ?? null) === false);
            if (!$makesPrivate) {
                continue;
            }
            $itemId = $change['item_id'] ?? null;
            if (!is_int($itemId) || $itemId < 1) {
                throw new \InvalidArgumentException('Invalid item ID in private transition.');
            }
            $ids[$itemId] = $itemId;
        }
        return array_values($ids);
    }

    public static function publicItemListConflicts(
        Connection $connection,
        array $changes,
        int $itemListClassId,
        array $itemListPropertyIds,
        bool $allowActiveItemListBreak
    ): array {
        if ($allowActiveItemListBreak) {
            return [];
        }
        $itemIds = self::privateTransitionItemIds($changes);
        if (!$itemIds) {
            return [];
        }
        return self::findPublicItemLists($connection, $itemIds, $itemListClassId, $itemListPropertyIds);
    }

    public static function findPublicItemLists(
        Connection $connection,
        array $itemIds,
        int $itemListClassId,
        array $itemListPropertyIds
    ): array {
        $itemIds = array_values(array_unique(array_filter(
            $itemIds,
            static fn ($id) => is_int($id) && $id > 0
        )));
        if (!$itemIds) {
            return [];
        }
        if (
            count($itemIds) > self::MAX_ITEMS
            || $itemListClassId < 1
            || count($itemListPropertyIds) !== 2
            || count(array_unique($itemListPropertyIds)) !== 2
            || array_filter($itemListPropertyIds, static fn ($id) => !is_int($id) || $id < 1)
        ) {
            throw new \InvalidArgumentException('Invalid ItemList mapping or item IDs.');
        }

        $matches = [];
        foreach (array_chunk($itemIds, self::QUERY_CHUNK_SIZE) as $chunkIndex => $chunk) {
            $params = [
                'itemlist_class_id' => $itemListClassId,
                'has_part_property_id' => $itemListPropertyIds[0],
                'item_list_element_property_id' => $itemListPropertyIds[1],
            ];
            $placeholders = [];
            foreach ($chunk as $index => $itemId) {
                $key = 'item_id_' . $chunkIndex . '_' . $index;
                $placeholders[] = ':' . $key;
                $params[$key] = $itemId;
            }
            $rows = $connection->executeQuery(
                'SELECT DISTINCT v.value_resource_id AS item_id, parent.id AS itemlist_id, '
                . 'COALESCE(parent.title, \'\') AS title '
                . 'FROM value v FORCE INDEX (idx_property_value_resource) '
                . 'INNER JOIN resource parent ON parent.id=v.resource_id '
                . 'WHERE v.value_resource_id IN (' . implode(', ', $placeholders) . ') '
                . 'AND v.property_id IN (:has_part_property_id, :item_list_element_property_id) '
                . 'AND parent.resource_class_id=:itemlist_class_id AND parent.is_public=1 '
                . 'ORDER BY v.value_resource_id, parent.id',
                $params
            )->fetchAllAssociative();
            foreach ($rows as $row) {
                $itemId = filter_var($row['item_id'] ?? null, FILTER_VALIDATE_INT);
                $listId = filter_var($row['itemlist_id'] ?? null, FILTER_VALIDATE_INT);
                if (!$itemId || !$listId) {
                    throw new \RuntimeException('Invalid public ItemList query result.');
                }
                $matches[$itemId][] = [
                    'id' => $listId,
                    'title' => (string) ($row['title'] ?? ''),
                ];
            }
        }
        return $matches;
    }

    public static function privateRetiredCondition(string $resourceAlias = 'r'): string
    {
        $alias = self::validatedAlias($resourceAlias);
        return $alias . '.is_public = 0 AND EXISTS (SELECT 1 FROM dexgrid_ai_proposals retired '
            . 'WHERE retired.item_id = ' . $alias . '.id AND retired.status = \'applied\' '
            . 'AND retired.field_name = \'lifecycle\' AND retired.proposed_value '
            . "IN ('unpublish_expired', 'tombstone_closed'))";
    }

    public static function privateDraftCondition(string $resourceAlias = 'r'): string
    {
        $alias = self::validatedAlias($resourceAlias);
        return $alias . '.is_public = 0 AND NOT EXISTS (SELECT 1 FROM dexgrid_ai_proposals retired '
            . 'WHERE retired.item_id = ' . $alias . '.id AND retired.status = \'applied\' '
            . 'AND retired.field_name = \'lifecycle\' AND retired.proposed_value '
            . "IN ('unpublish_expired', 'tombstone_closed'))";
    }

    public static function isPrivateRetired(bool $isPublic, array $proposals): bool
    {
        if ($isPublic) {
            return false;
        }
        foreach ($proposals as $proposal) {
            if (
                is_array($proposal)
                && ($proposal['status'] ?? null) === 'applied'
                && ($proposal['field_name'] ?? null) === 'lifecycle'
                && in_array($proposal['proposed_value'] ?? null, self::RETIRED_ACTIONS, true)
            ) {
                return true;
            }
        }
        return false;
    }

    public static function tombstoneClosedChange(int $itemId): array
    {
        if ($itemId < 1) {
            throw new \InvalidArgumentException('Invalid tombstone item ID.');
        }
        return [
            'item_id' => $itemId,
            'action' => 'update',
            'fields' => ['is_public' => false],
            'lifecycle_action' => 'tombstone_closed',
        ];
    }

    private static function validatedAlias(string $alias): string
    {
        if (!preg_match('/\A[a-z][a-z0-9_]*\z/', $alias)) {
            throw new \InvalidArgumentException('Invalid resource SQL alias.');
        }
        return $alias;
    }
}
