<?php
namespace DexGrid\Controller\Api;

use DexGrid\Service\ProposalStore;
use Doctrine\ORM\EntityManagerInterface;
use Laminas\Mvc\Controller\AbstractActionController;
use Omeka\Entity\Item;
use Omeka\Permissions\Acl;

class ProposalsController extends AbstractActionController
{
    private const MAX_BODY_BYTES = 8 * 1024 * 1024;

    private ProposalStore $proposalStore;
    private EntityManagerInterface $entityManager;
    private Acl $acl;

    public function __construct(
        ProposalStore $proposalStore,
        EntityManagerInterface $entityManager,
        Acl $acl
    ) {
        $this->proposalStore = $proposalStore;
        $this->entityManager = $entityManager;
        $this->acl = $acl;
    }

    public function importAction()
    {
        if (!$this->getRequest()->isPost()) {
            return $this->jsonResponse(405, ['error' => 'method_not_allowed']);
        }
        $query = $this->params()->fromQuery();
        if (
            !is_string($query['key_identity'] ?? null) || trim($query['key_identity']) === ''
            || !is_string($query['key_credential'] ?? null) || trim($query['key_credential']) === ''
        ) {
            return $this->jsonResponse(401, ['error' => 'api_key_required']);
        }
        $identity = $this->identity();
        if (!$identity) {
            return $this->jsonResponse(401, ['error' => 'api_key_invalid']);
        }
        if (
            !method_exists($identity, 'getRole')
            || !in_array($identity->getRole(), ['global_admin', 'site_admin'], true)
        ) {
            return $this->jsonResponse(403, ['error' => 'admin_api_key_required']);
        }

        $contentLength = $this->getRequest()->getHeaders()->get('Content-Length');
        $declaredLength = $contentLength ? $contentLength->getFieldValue() : '';
        if (!is_string($declaredLength) || !ctype_digit($declaredLength)) {
            return $this->jsonResponse(411, ['error' => 'content_length_required']);
        }
        if (strlen($declaredLength) > 8 || (int) $declaredLength < 1 || (int) $declaredLength > self::MAX_BODY_BYTES) {
            return $this->jsonResponse(413, ['error' => 'proposal_batch_size_invalid']);
        }
        $raw = $this->getRequest()->getContent();
        if (!is_string($raw) || strlen($raw) !== (int) $declaredLength) {
            return $this->jsonResponse(400, ['error' => 'proposal_body_length_mismatch']);
        }
        try {
            $payload = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            return $this->jsonResponse(400, ['error' => 'invalid_json']);
        }
        if (!is_array($payload) || array_is_list($payload)) {
            return $this->jsonResponse(400, ['error' => 'invalid_proposal_batch']);
        }
        $pruneUnseenPending = false;
        if (array_key_exists('prune_unseen_pending', $payload)) {
            if (!is_bool($payload['prune_unseen_pending'])) {
                return $this->jsonResponse(400, ['error' => 'invalid_prune_unseen_pending']);
            }
            $pruneUnseenPending = $payload['prune_unseen_pending'];
            unset($payload['prune_unseen_pending']);
        }

        try {
            $this->proposalStore->ensureSchema();
            $result = $this->proposalStore->importBatch(
                $payload,
                function (int $itemId): bool {
                    $item = $this->entityManager->find(Item::class, $itemId);
                    return $item !== null && $this->acl->userIsAllowed($item, 'update');
                },
                $pruneUnseenPending
            );
            return $this->jsonResponse(200, ['status' => 'accepted'] + $result);
        } catch (\DomainException $exception) {
            return $this->jsonResponse(403, ['error' => 'proposal_item_edit_forbidden']);
        } catch (\InvalidArgumentException $exception) {
            return $this->jsonResponse(400, ['error' => $exception->getMessage()]);
        } catch (\Throwable $exception) {
            error_log('DexGrid ProposalBatch API import failed: ' . get_class($exception));
            return $this->jsonResponse(500, ['error' => 'proposal_import_failed']);
        }
    }

    private function jsonResponse(int $status, array $payload)
    {
        $response = $this->getResponse();
        $response->setStatusCode($status);
        $response->getHeaders()->addHeaderLine('Content-Type', 'application/json; charset=utf-8');
        $response->setContent(json_encode($payload, JSON_THROW_ON_ERROR));
        return $response;
    }
}
