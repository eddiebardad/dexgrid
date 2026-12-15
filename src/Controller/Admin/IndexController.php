<?php
namespace DexGrid\Controller\Admin;

use DexGrid\Service\ProposalStore;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Laminas\Form\Element\Csrf;
use Laminas\Http\Response\Stream as StreamResponse;
use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\View\Model\JsonModel;
use Laminas\View\Model\ViewModel;

class IndexController extends AbstractActionController
{
    private const LOADER_MAX_BYTES = 32 * 1024 * 1024;
    private const LOADER_MAX_ROWS = 50000;
    private const LOADER_MAX_IDS = 50000;
    private const FILTER_BODY_MAX_BYTES = 1024 * 1024;
    private const FILTER_IDS_MAX_CHARS = 550000;
    private const PROPOSAL_MAX_BYTES = 8 * 1024 * 1024;
    private const PROPOSAL_REF_MAX = 12868;
    private const PROPERTY_TERMS = [
        'title' => 'schema:name',
        'title_dc' => 'dcterms:title',
        'provider' => 'schema:provider',
        'category' => 'schema:about',
        'category_dc' => 'dcterms:subject',
        'level' => 'schema:educationalLevel',
        'credential' => 'schema:educationalCredentialAwarded',
        'language' => 'schema:inLanguage',
        'duration' => 'schema:timeRequired',
        'keywords' => 'schema:keywords',
        'description' => 'schema:description',
        'description_dc' => 'dcterms:description',
        'source_url' => 'schema:url',
        'slug' => 'schema:alternateName',
        'canonical' => 'dcterms:identifier',
        'itemlist_haspart' => 'schema:hasPart',
        'itemlist_element' => 'schema:itemListElement',
        'publisher' => 'schema:publisher',
        'is_free' => 'schema:isAccessibleForFree',
    ];
    private const CUSTOM_VOCABULARY_LABELS = [
        'category' => 'Cursodex — Categorías',
        'level' => 'Cursodex — Niveles Educativos',
        'credential' => 'Cursodex — Credenciales y Acceso',
    ];
    private const RESOURCE_CLASS_TERM = 'schema:Course';
    private const ITEM_LIST_RESOURCE_CLASS_TERM = 'schema:ItemList';
    private const LOADER_FIELD_LABELS = [
        'is_public' => 'Estado',
        'title' => 'Título',
        'category' => 'Categoría',
        'level' => 'Nivel',
        'credential' => 'Credencial',
        'language' => 'Idioma',
        'duration' => 'Duración',
        'keywords' => 'Keywords',
        'description' => 'Descripción',
    ];
    private const EXPORT_COLUMNS = [
        'id' => 'ID',
        'title' => 'Título',
        'is_public' => 'Estado',
        'category' => 'Categoría',
        'provider' => 'Proveedor',
        'level' => 'Nivel',
        'credential' => 'Credencial',
        'language' => 'Idioma',
        'duration' => 'Duración',
        'keywords' => 'Keywords',
        'keywords_count' => 'N.º keywords',
        'description' => 'Descripción',
        'description_length' => 'Long. descripción',
        'source_url' => 'URL fuente',
        'slug' => 'Slug',
        'editor' => 'Editor',
        'is_free' => 'Acceso gratuito',
        'has_thumbnail' => 'Miniatura',
        'created' => 'Creado',
        'modified' => 'Modificado',
        'links' => 'Enlaces',
    ];

    private Connection $connection;
    private ProposalStore $proposalStore;
    private array $schemaPropertyIds = [];
    private array $customVocabularies = [];
    private ?int $resolvedResourceClassId = null;
    private ?int $resolvedItemListClassId = null;
    private ?bool $dexProfilesAuditReady = null;
    private string $socketPath;
    private string $qualityCachePath;
    private string $tempDir;

    public function __construct(
        Connection $connection,
        string $socketPath,
        string $qualityCachePath,
        string $tempDir,
        ProposalStore $proposalStore
    ) {
        $this->connection = $connection;
        $this->proposalStore = $proposalStore;
        $this->socketPath = $socketPath;
        $this->qualityCachePath = $qualityCachePath;
        $this->tempDir = $tempDir;
    }

    public function indexAction()
    {
        if (!$this->authorized()) {
            return $this->forbidden();
        }
        $csrf = $this->csrfElement();
        $activeJob = $this->callRunner('/dexgrid/active-job', null, 200);
        if (
            !$activeJob instanceof JsonModel
            || $this->getResponse()->getStatusCode() !== 200
            || isset($activeJob->getVariables()['error'])
        ) {
            throw new \RuntimeException('DexGrid active job status is unavailable.');
        }
        $vocabularyData = $this->vocabularyData();
        $view = new ViewModel([
            'csrfToken' => $csrf->getValue(),
            'endpoint' => '/admin/dex-grid',
            'uploadMaxFilesize' => (string) ini_get('upload_max_filesize'),
            'postMaxSize' => (string) ini_get('post_max_size'),
            'bootstrap' => [
                'vocabularies' => $vocabularyData['vocabularies'],
                'options' => $vocabularyData['options'],
                'activeJob' => $activeJob->getVariable('job'),
                'initialItems' => $this->queryItems(['page' => 1, 'per_page' => 50]),
            ],
        ]);
        return $view;
    }

    public function itemsAction()
    {
        if (!$this->authorized()) {
            return $this->forbidden();
        }
        try {
            $query = $this->params()->fromQuery();
            if ($this->getRequest()->isPost()) {
                $rawBody = $this->getRequest()->getContent();
                if (!is_string($rawBody) || strlen($rawBody) > self::FILTER_BODY_MAX_BYTES) {
                    return $this->jsonError(413, 'cart_filter_too_large');
                }
                $body = json_decode($rawBody, true);
                if ($body === null) {
                    return $this->jsonError(400, 'invalid_filter');
                }
                if (!is_array($body)) {
                    return $this->jsonError(400, 'invalid_filter');
                }
                $query = array_merge($query, $body);
            } elseif (!$this->getRequest()->isGet()) {
                return $this->jsonError(405, 'method_not_allowed');
            }
            return new JsonModel($this->queryItems($query));
        } catch (\InvalidArgumentException $exception) {
            return $this->jsonError(400, 'invalid_filter');
        } catch (\Doctrine\DBAL\Exception | \RuntimeException $exception) {
            return $this->jsonError(500, 'items_unavailable');
        }
    }

    public function vocabulariesAction()
    {
        if (!$this->authorized()) {
            return $this->forbidden();
        }
        try {
            return new JsonModel($this->vocabularyData());
        } catch (\Doctrine\DBAL\Exception | \RuntimeException $exception) {
            return $this->jsonError(500, 'vocabularies_unavailable');
        }
    }

    public function csrfAction()
    {
        if (!$this->authorized()) {
            return $this->forbidden();
        }
        $response = $this->getResponse();
        $response->getHeaders()->addHeaderLine('Cache-Control', 'no-store');
        $response->getHeaders()->addHeaderLine('Pragma', 'no-cache');
        if (!$this->getRequest()->isGet()) {
            return $this->jsonError(405, 'method_not_allowed');
        }
        $requestedWith = $this->getRequest()->getHeaders()->get('X-Requested-With');
        $fetchSite = $this->getRequest()->getHeaders()->get('Sec-Fetch-Site');
        if (
            !$requestedWith
            || $requestedWith->getFieldValue() !== 'XMLHttpRequest'
            || ($fetchSite && strtolower(trim($fetchSite->getFieldValue())) === 'cross-site')
        ) {
            return $this->jsonError(403, 'csrf_refresh_forbidden');
        }
        return new JsonModel(['csrf' => $this->csrfElement()->getValue()]);
    }

    public function dryRunAction()
    {
        return $this->runnerPost('/dexgrid/dry-run', 200, function (array &$request): ?JsonModel {
            $allowBreak = $request['allow_active_itemlist_break'] ?? false;
            if (!is_bool($allowBreak)) {
                return $this->jsonError(400, 'invalid_itemlist_override');
            }
            $proposalRefs = $request['proposal_refs'] ?? [];
            if (!is_array($proposalRefs)) {
                return $this->jsonError(400, 'invalid_proposal_request');
            }
            unset($request['allow_active_itemlist_break'], $request['proposal_refs']);
            if ($proposalRefs) {
                $proposalError = $this->prepareProposalApplication(
                    $proposalRefs,
                    $request['changes'] ?? null,
                    false
                );
                if ($proposalError) {
                    return $proposalError;
                }
            } elseif ($this->hasUnverifiedLifecycleMarker($request['changes'] ?? null)) {
                return $this->jsonError(400, 'invalid_proposal_request');
            }
            return $this->activeItemListConflictResponse($request['changes'] ?? null, $allowBreak);
        });
    }

    public function applyAction()
    {
        if (!$this->authorized()) {
            return $this->forbidden();
        }
        $rawBody = $this->getRequest()->getContent();
        if (!is_string($rawBody) || strlen($rawBody) > 4 * 1024 * 1024) {
            return $this->jsonError(413, 'apply_request_too_large');
        }
        $request = $this->readPost();
        if ($request === null) {
            return $this->jsonError(400, 'invalid_request');
        }
        if (!$this->validCsrf()) {
            return $this->jsonError(403, 'csrf_token_invalid');
        }
        $allowBreak = $request['allow_active_itemlist_break'] ?? false;
        if (!is_bool($allowBreak)) {
            return $this->jsonError(400, 'invalid_itemlist_override');
        }
        $proposalRefs = $request['proposal_refs'] ?? [];
        if (!is_array($proposalRefs)) {
            return $this->jsonError(400, 'invalid_proposal_request');
        }
        unset($request['proposal_refs'], $request['allow_active_itemlist_break']);
        $mappingError = $this->mappingErrorResponse();
        if ($mappingError) {
            return $mappingError;
        }
        $itemListError = $this->activeItemListConflictResponse($request['changes'] ?? null, $allowBreak);
        if ($itemListError) {
            return $itemListError;
        }
        if ($proposalRefs) {
            $proposalError = $this->prepareProposalApplication(
                $proposalRefs,
                $request['changes'] ?? null
            );
            if ($proposalError) {
                return $proposalError;
            }
        } elseif ($this->hasUnverifiedLifecycleMarker($request['changes'] ?? null)) {
            return $this->jsonError(400, 'invalid_proposal_request');
        }
        $identity = $this->identity();
        $name = method_exists($identity, 'getName') ? trim((string) $identity->getName()) : '';
        $email = method_exists($identity, 'getEmail') ? trim((string) $identity->getEmail()) : '';
        $userId = method_exists($identity, 'getId') ? (string) $identity->getId() : '';
        $request['actor'] = $name ?: ($email ?: $userId);
        if ($request['actor'] === '') {
            return $this->jsonError(500, 'actor_unavailable');
        }
        return $this->callRunner('/dexgrid/apply', $request, 202);
    }

    public function rollbackAction()
    {
        return $this->runnerPost('/dexgrid/rollback', 202);
    }

    public function jobStatusAction()
    {
        if (!$this->authorized()) {
            return $this->forbidden();
        }
        $jobId = (string) $this->params()->fromQuery('id', '');
        if (!preg_match('/\A[a-f0-9]{32}\z/', $jobId)) {
            return $this->jsonError(400, 'invalid_job_id');
        }
        return $this->callRunner('/dexgrid/jobs/' . $jobId, null, 200);
    }

    public function batchesAction()
    {
        if (!$this->authorized()) {
            return $this->forbidden();
        }
        return $this->callRunner('/dexgrid/batches', null, 200);
    }

    public function activeJobAction()
    {
        if (!$this->authorized()) {
            return $this->forbidden();
        }
        if (!$this->getRequest()->isGet()) {
            return $this->jsonError(405, 'method_not_allowed');
        }
        return $this->callRunner('/dexgrid/active-job', null, 200);
    }

    public function parseLoaderAction()
    {
        if (!$this->authorized()) {
            return $this->forbidden();
        }
        if (!$this->getRequest()->isPost()) {
            return $this->jsonError(405, 'method_not_allowed');
        }
        if (!$this->validCsrf()) {
            return $this->jsonError(403, 'csrf_token_invalid');
        }

        $postLimit = (string) ini_get('post_max_size');
        $contentLength = filter_var($_SERVER['CONTENT_LENGTH'] ?? null, FILTER_VALIDATE_INT);
        $postLimitBytes = $this->iniSizeBytes($postLimit);
        if ($contentLength !== false && $postLimitBytes > 0 && $contentLength > $postLimitBytes) {
            return $this->jsonError(413, "El archivo supera el límite de solicitud PHP ({$postLimit}).");
        }

        $files = $this->getRequest()->getFiles()->toArray();
        $file = $files['file'] ?? null;
        if (!is_array($file)) {
            return $this->jsonError(400, 'Selecciona un archivo .csv para analizar.');
        }

        $temporaryPath = is_string($file['tmp_name'] ?? null) ? $file['tmp_name'] : '';
        try {
            $error = filter_var($file['error'] ?? UPLOAD_ERR_NO_FILE, FILTER_VALIDATE_INT);
            if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
                return $this->jsonError(
                    413,
                    "El archivo supera el límite PHP (archivo: " . (string) ini_get('upload_max_filesize')
                    . ", solicitud: {$postLimit})."
                );
            }
            if ($error !== UPLOAD_ERR_OK || $temporaryPath === '' || !is_uploaded_file($temporaryPath)) {
                return $this->jsonError(400, 'No se pudo recibir el archivo CSV. Comprueba el tamaño y vuelve a intentarlo.');
            }
            $filename = (string) ($file['name'] ?? '');
            if (strtolower(pathinfo($filename, PATHINFO_EXTENSION)) !== 'csv') {
                return $this->jsonError(
                    400,
                    'El Loader solo admite archivos .csv. Si trabajaste en Excel o Calc, guárdalo como CSV UTF-8 (*.csv) antes de subirlo.'
                );
            }
            $size = filesize($temporaryPath);
            if (!is_int($size) || $size < 1 || $size > self::LOADER_MAX_BYTES) {
                return $this->jsonError(413, 'El CSV debe tener entre 1 byte y 32 MiB.');
            }
            $raw = file_get_contents($temporaryPath);
            if (!is_string($raw)) {
                return $this->jsonError(400, 'No se pudo leer el archivo CSV.');
            }
            if (
                str_starts_with($raw, "PK\x03\x04")
                || str_starts_with($raw, "\xD0\xCF\x11\xE0")
                || str_contains($raw, "\x00")
            ) {
                return $this->jsonError(
                    400,
                    'El Loader solo admite archivos .csv. Si trabajaste en Excel o Calc, guárdalo como CSV UTF-8 (*.csv) antes de subirlo.'
                );
            }

            $ignoreEmptyValue = $this->params()->fromPost('ignore_empty', '1');
            if (!in_array((string) $ignoreEmptyValue, ['0', '1', 'true', 'false'], true)) {
                return $this->jsonError(400, 'La opción para ignorar celdas vacías no es válida.');
            }
            $ignoreEmpty = in_array((string) $ignoreEmptyValue, ['1', 'true'], true);
            $selectedFields = $this->loaderSelectedFields($this->params()->fromPost('selected_fields'));
            if ($selectedFields === []) {
                return $this->jsonError(400, 'Selecciona al menos una columna editable del CSV.');
            }
            return new JsonModel($this->parseLoaderCsv($raw, $ignoreEmpty, $selectedFields));
        } catch (\InvalidArgumentException $exception) {
            return $this->jsonError(400, $exception->getMessage());
        } catch (\Doctrine\DBAL\Exception | \RuntimeException $exception) {
            error_log('DexGrid Loader failed: ' . $exception->getMessage());
            return $this->jsonError(500, 'No se pudo analizar el CSV; no se modificó ningún curso.');
        } finally {
            if ($temporaryPath !== '' && is_uploaded_file($temporaryPath) && is_file($temporaryPath)) {
                if (!unlink($temporaryPath)) {
                    error_log('DexGrid Loader temporary upload cleanup failed.');
                }
            }
        }
    }

    public function importProposalsAction()
    {
        if (!$this->authorized()) {
            return $this->forbidden();
        }
        if (!$this->getRequest()->isPost()) {
            return $this->jsonError(405, 'method_not_allowed');
        }
        if (!$this->validCsrf()) {
            return $this->jsonError(403, 'csrf_token_invalid');
        }
        $files = $this->getRequest()->getFiles()->toArray();
        $file = $files['file'] ?? null;
        if (!is_array($file)) {
            return $this->jsonError(400, 'proposal_file_required');
        }
        $temporaryPath = is_string($file['tmp_name'] ?? null) ? $file['tmp_name'] : '';
        try {
            $error = filter_var($file['error'] ?? UPLOAD_ERR_NO_FILE, FILTER_VALIDATE_INT);
            if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
                return $this->jsonError(413, 'proposal_batch_size_invalid');
            }
            if ($error !== UPLOAD_ERR_OK || $temporaryPath === '' || !is_uploaded_file($temporaryPath)) {
                return $this->jsonError(400, 'proposal_upload_failed');
            }
            if (strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION)) !== 'json') {
                return $this->jsonError(400, 'proposal_file_must_be_json');
            }
            $size = filesize($temporaryPath);
            if (!is_int($size) || $size < 1 || $size > self::PROPOSAL_MAX_BYTES) {
                return $this->jsonError(413, 'proposal_batch_size_invalid');
            }
            $raw = file_get_contents($temporaryPath);
            if (!is_string($raw)) {
                return $this->jsonError(400, 'proposal_file_unreadable');
            }
            try {
                $payload = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                return $this->jsonError(400, 'invalid_json');
            }
            if (!is_array($payload) || array_is_list($payload)) {
                return $this->jsonError(400, 'invalid_proposal_batch');
            }
            $services = $this->getEvent()->getApplication()->getServiceManager();
            $acl = $services->get('Omeka\Acl');
            $entityManager = $services->get('Omeka\EntityManager');
            $result = $this->proposalStore->importBatch(
                $payload,
                static function (int $itemId) use ($acl, $entityManager): bool {
                    $item = $entityManager->find('Omeka\Entity\Item', $itemId);
                    return $item !== null && $acl->userIsAllowed($item, 'update');
                }
            );
            return new JsonModel(['status' => 'accepted'] + $result);
        } catch (\DomainException $exception) {
            return $this->jsonError(403, 'proposal_item_edit_forbidden');
        } catch (\InvalidArgumentException $exception) {
            return $this->jsonError(400, $exception->getMessage());
        } catch (\Throwable $exception) {
            error_log('DexGrid proposal import failed: ' . get_class($exception));
            return $this->jsonError(500, 'proposal_import_failed');
        } finally {
            if ($temporaryPath !== '' && is_uploaded_file($temporaryPath) && is_file($temporaryPath)) {
                if (!unlink($temporaryPath)) {
                    error_log('DexGrid proposal upload cleanup failed.');
                }
            }
        }
    }

    public function proposalDismissAction()
    {
        if (!$this->authorized()) {
            return $this->forbidden();
        }
        if (!$this->getRequest()->isPost()) {
            return $this->jsonError(405, 'method_not_allowed');
        }
        if (!$this->validCsrf()) {
            return $this->jsonError(403, 'csrf_token_invalid');
        }
        if (strlen((string) $this->getRequest()->getContent()) > self::FILTER_BODY_MAX_BYTES) {
            return $this->jsonError(413, 'proposal_action_too_large');
        }
        $request = $this->readPost();
        if (!is_array($request) || !is_array($request['proposal_ids'] ?? null)) {
            return $this->jsonError(400, 'invalid_proposal_request');
        }
        try {
            $dismissed = $this->proposalStore->dismiss($request['proposal_ids']);
            return new JsonModel(['dismissed' => $dismissed]);
        } catch (\InvalidArgumentException $exception) {
            return $this->jsonError(400, 'invalid_proposal_request');
        } catch (\Throwable $exception) {
            error_log('DexGrid proposal dismissal failed: ' . get_class($exception));
            return $this->jsonError(500, 'proposal_dismissal_failed');
        }
    }

    public function proposalCompleteAction()
    {
        if (!$this->authorized()) {
            return $this->forbidden();
        }
        if (!$this->getRequest()->isPost()) {
            return $this->jsonError(405, 'method_not_allowed');
        }
        if (!$this->validCsrf()) {
            return $this->jsonError(403, 'csrf_token_invalid');
        }
        if (strlen((string) $this->getRequest()->getContent()) > self::FILTER_BODY_MAX_BYTES) {
            return $this->jsonError(413, 'proposal_action_too_large');
        }
        $request = $this->readPost();
        if (!is_array($request) || !is_string($request['mode'] ?? null)) {
            return $this->jsonError(400, 'invalid_proposal_request');
        }
        if ($request['mode'] === 'undo') {
            return $this->completeProposalUndo($request);
        }
        if ($request['mode'] !== 'apply' || !is_array($request['proposal_refs'] ?? null)) {
            return $this->jsonError(400, 'invalid_proposal_request');
        }
        $jobId = $request['job_id'] ?? null;
        if (!is_string($jobId) || !preg_match('/\A[a-f0-9]{32}\z/', $jobId)) {
            return $this->jsonError(400, 'invalid_job_id');
        }
        try {
            $job = $this->callRunner('/dexgrid/jobs/' . $jobId, null, 200);
            if (
                !$job instanceof JsonModel
                || $this->getResponse()->getStatusCode() !== 200
                || $job->getVariable('type') !== 'dexgrid_apply'
                || $job->getVariable('status') !== 'done'
            ) {
                return $this->jsonError(409, 'proposal_apply_job_not_complete');
            }
            $result = $job->getVariable('result');
            $batchId = is_array($result) ? ($result['batch_id'] ?? null) : null;
            if (!is_string($batchId) || !preg_match('/\Abatch_[0-9]{8}_[0-9]{6}_[a-f0-9]{32}\z/', $batchId)) {
                return $this->jsonError(409, 'proposal_apply_batch_unavailable');
            }
            $batchResponse = $this->callRunner('/dexgrid/batches', null, 200);
            $batch = $this->findRunnerBatch($batchResponse, $batchId);
            if ($batch === null) {
                return $this->jsonError(503, 'proposal_apply_batch_unavailable');
            }
            $refs = $this->normalizeProposalRefs($request['proposal_refs']);
            $proposalsById = $this->proposalStore->findMany(array_column($refs, 'proposal_id'));
            $proposals = array_values(array_filter(
                $proposalsById,
                static fn ($proposal) => $proposal['status'] === 'pending'
            ));
            $currentValues = $this->readCurrentProposalValues($proposals);
            $applied = 0;
            foreach ($refs as $ref) {
                $proposal = $proposalsById[$ref['proposal_id']] ?? null;
                if ($proposal && !$this->proposalReferenceMatches($ref, $proposal)) {
                    return $this->jsonError(400, 'invalid_proposal_request');
                }
                if (
                    !$proposal || $proposal['status'] !== 'pending'
                    || !$this->proposalAppliedInBatch($proposal, $batch['changes'] ?? [])
                    || !$this->proposalMatchesCurrentValue($proposal, $currentValues)
                ) {
                    continue;
                }
                $this->proposalStore->markApplied(
                    (int) $proposal['id'],
                    $proposal['previous_applied_value'],
                    $batchId
                );
                $applied++;
            }
            return new JsonModel(['applied' => $applied, 'batch_id' => $batchId]);
        } catch (\InvalidArgumentException $exception) {
            return $this->jsonError(400, 'invalid_proposal_request');
        } catch (\Throwable $exception) {
            error_log('DexGrid proposal completion failed: ' . get_class($exception));
            return $this->jsonError(500, 'proposal_completion_failed');
        }
    }

    public function proposalUndoAction()
    {
        if (!$this->authorized()) {
            return $this->forbidden();
        }
        if (!$this->getRequest()->isPost()) {
            return $this->jsonError(405, 'method_not_allowed');
        }
        if (!$this->validCsrf()) {
            return $this->jsonError(403, 'csrf_token_invalid');
        }
        if (strlen((string) $this->getRequest()->getContent()) > self::FILTER_BODY_MAX_BYTES) {
            return $this->jsonError(413, 'proposal_action_too_large');
        }
        $request = $this->readPost();
        if (!is_array($request)) {
            return $this->jsonError(400, 'invalid_proposal_request');
        }
        $proposalId = filter_var($request['proposal_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$proposalId || $proposalId < 1) {
            return $this->jsonError(400, 'invalid_proposal_id');
        }
        $proposal = $this->proposalStore->find($proposalId);
        if (
            !$proposal || $proposal['status'] !== 'applied'
            || !is_string($proposal['apply_group_id'])
            || !preg_match('/\Abatch_[0-9]{8}_[0-9]{6}_[a-f0-9]{32}\z/', $proposal['apply_group_id'])
        ) {
            return $this->jsonError(409, 'proposal_undo_unavailable');
        }
        $queued = $this->callRunner('/dexgrid/rollback', [
            'batch_id' => $proposal['apply_group_id'],
            'force' => false,
            'request_id' => bin2hex(random_bytes(16)),
        ], 202);
        if (!$queued instanceof JsonModel || $this->getResponse()->getStatusCode() !== 202) {
            return $queued;
        }
        return new JsonModel([
            'job_id' => $queued->getVariable('job_id'),
            'status' => $queued->getVariable('status'),
            'proposal_id' => $proposalId,
        ]);
    }

    public function exportAction()
    {
        if (!$this->authorized()) {
            return $this->forbidden();
        }
        if ($this->getRequest()->isPost()) {
            $rawBody = $this->getRequest()->getContent();
            if (!is_string($rawBody) || strlen($rawBody) > self::FILTER_BODY_MAX_BYTES) {
                return $this->jsonError(413, 'export_filter_too_large');
            }
            $body = json_decode($rawBody, true);
            if (!is_array($body)) {
                return $this->jsonError(400, 'invalid_export_request');
            }
            $query = array_merge($this->params()->fromQuery(), $body);
        } elseif ($this->getRequest()->isGet()) {
            $query = $this->params()->fromQuery();
        } else {
            return $this->jsonError(405, 'method_not_allowed');
        }
        try {
            $format = $this->queryString($query, 'format', 4);
            if (!in_array($format, ['xlsx', 'csv'], true)) {
                throw new \InvalidArgumentException('Invalid export format.');
            }
            $this->resolveRequiredMappings();
            $columns = $this->requestedExportColumns($query);
            return $this->createExportResponse($query, $format, $columns);
        } catch (\InvalidArgumentException $exception) {
            return $this->jsonError(400, 'invalid_export_request');
        } catch (\Throwable $exception) {
            error_log('DexGrid export failed: ' . $exception->getMessage());
            return $this->jsonError(500, 'export_unavailable');
        }
    }

    private function prepareProposalApplication($rawRefs, $rawChanges, bool $markPrepared = true): ?JsonModel
    {
        try {
            $refs = $this->normalizeProposalRefs($rawRefs);
            if (!$refs || !is_array($rawChanges) || !array_is_list($rawChanges)) {
                return $this->jsonError(400, 'invalid_proposal_request');
            }
            if (count($refs) > self::PROPOSAL_REF_MAX) {
                return $this->jsonError(400, 'too_many_proposal_references');
            }
            $proposalsById = $this->proposalStore->findMany(array_column($refs, 'proposal_id'));
            $proposals = [];
            $itemIds = [];
            $preparedValues = [];
            foreach ($refs as $ref) {
                $proposal = $proposalsById[$ref['proposal_id']] ?? null;
                if (!$proposal || $proposal['status'] !== 'pending') {
                    return $this->jsonError(409, 'proposal_no_longer_pending');
                }
                if (!$this->proposalReferenceMatches($ref, $proposal)) {
                    return $this->jsonError(400, 'invalid_proposal_request');
                }
                $proposal['force'] = $ref['force'];
                $proposals[] = $proposal;
                $itemIds[] = (int) $proposal['item_id'];
            }
            $currentValues = $this->readCurrentProposalValues($proposals);
            $manualOverrides = $this->manualOverrideFields(array_values(array_unique($itemIds)));
            $expected = [];
            foreach ($proposals as $proposal) {
                $itemId = (int) $proposal['item_id'];
                $field = $this->proposalFieldName($proposal);
                $current = $currentValues[$itemId][$field] ?? null;
                if ($current === null) {
                    return $this->jsonError(409, 'proposal_item_unavailable');
                }
                if (
                    $proposal['proposal_kind'] === 'field'
                    && hash_equals((string) $proposal['proposed_hash'], ProposalStore::normHash($current))
                ) {
                    if ($markPrepared) {
                        $this->proposalStore->markResolved((int) $proposal['id']);
                    }
                    return $this->jsonError(409, 'proposal_already_current');
                }
                $stale = ProposalStore::isStale($proposal, $current);
                $manual = in_array(
                    $field,
                    $manualOverrides[$itemId] ?? [],
                    true
                ) || ($field === 'lifecycle'
                    && in_array('is_public', $manualOverrides[$itemId] ?? [], true));
                if (($stale || $manual) && !$proposal['force']) {
                    return $this->jsonError(
                        409,
                        $stale ? 'proposal_stale_requires_individual_confirmation'
                            : 'proposal_manual_override_requires_individual_confirmation'
                    );
                }
                if ($proposal['force'] && count($proposals) !== 1) {
                    return $this->jsonError(400, 'force_requires_single_proposal');
                }

                if ($proposal['proposal_kind'] === 'field') {
                    $this->expectProposalChange(
                        $expected,
                        $itemId,
                        'update',
                        [(string) $proposal['field_name'] => (string) $proposal['proposed_value']]
                    );
                } else {
                    $error = $this->expectLifecycleChange($proposal, $expected, $currentValues);
                    if ($error) {
                        return $error;
                    }
                }
                $preparedValues[(int) $proposal['id']] = $current;
            }
            if (!$this->changesMatchExpected($rawChanges, $expected)) {
                return $this->jsonError(400, 'proposal_changes_do_not_match');
            }
            if ($markPrepared) {
                foreach ($preparedValues as $proposalId => $currentValue) {
                    $this->proposalStore->markPrepared($proposalId, $currentValue);
                }
            }
            return null;
        } catch (\InvalidArgumentException $exception) {
            return $this->jsonError(400, 'invalid_proposal_request');
        } catch (\Throwable $exception) {
            error_log('DexGrid proposal preflight failed: ' . get_class($exception));
            return $this->jsonError(503, 'proposal_preflight_unavailable');
        }
    }

    private function normalizeProposalRefs($rawRefs): array
    {
        if (!is_array($rawRefs) || !array_is_list($rawRefs) || count($rawRefs) > self::PROPOSAL_REF_MAX) {
            throw new \InvalidArgumentException('Invalid proposal references.');
        }
        $refs = [];
        $seen = [];
        foreach ($rawRefs as $ref) {
            if (
                !is_array($ref) || array_is_list($ref)
                || array_diff(array_keys($ref), ['proposal_id', 'force', 'field'])
            ) {
                throw new \InvalidArgumentException('Invalid proposal reference.');
            }
            $proposalId = $ref['proposal_id'] ?? null;
            $force = $ref['force'] ?? false;
            if (is_string($proposalId) && preg_match('/\A[1-9][0-9]*\z/', $proposalId)) {
                $proposalId = filter_var($proposalId, FILTER_VALIDATE_INT);
            }
            $field = $ref['field'] ?? null;
            if (is_string($field)) {
                $field = trim($field);
                if ($field === '') {
                    $field = null;
                }
            }
            if (
                !is_int($proposalId) || $proposalId < 1 || !is_bool($force)
                || ($field !== null && (!is_string($field)
                    || !in_array($field, ['category', 'level', 'description', 'lifecycle', 'is_public'], true)))
                || isset($seen[$proposalId])
            ) {
                throw new \InvalidArgumentException('Invalid proposal reference.');
            }
            $seen[$proposalId] = true;
            $normalized = ['proposal_id' => $proposalId, 'force' => $force];
            if ($field !== null) {
                $normalized['field'] = $field;
            }
            $refs[] = $normalized;
        }
        return $refs;
    }

    private function proposalReferenceMatches(array $reference, array $proposal): bool
    {
        $referenceField = $reference['field'] ?? null;
        if ($referenceField === null || $referenceField === '') {
            return true;
        }
        if (($proposal['proposal_kind'] ?? null) === 'lifecycle') {
            return in_array($referenceField, ['lifecycle', 'is_public'], true)
                && in_array((string) ($proposal['field_name'] ?? ''), ['', 'lifecycle', 'is_public'], true);
        }
        return $referenceField === (string) ($proposal['field_name'] ?? '');
    }

    private function proposalFieldName(array $proposal): string
    {
        return ($proposal['proposal_kind'] ?? null) === 'lifecycle'
            ? 'lifecycle'
            : (string) ($proposal['field_name'] ?? '');
    }

    private function expectProposalChange(array &$expected, int $itemId, string $action, array $fields): void
    {
        if (!isset($expected[$itemId])) {
            $expected[$itemId] = ['action' => $action, 'fields' => []];
        }
        if ($expected[$itemId]['action'] !== $action) {
            throw new \InvalidArgumentException('Conflicting proposal actions.');
        }
        foreach ($fields as $field => $value) {
            if (array_key_exists($field, $expected[$itemId]['fields'])) {
                throw new \InvalidArgumentException('Conflicting proposal fields.');
            }
            $expected[$itemId]['fields'][$field] = $value;
        }
    }

    private function expectLifecycleChange(
        array $proposal,
        array &$expected,
        array $currentValues
    ): ?JsonModel {
        $action = (string) $proposal['proposed_value'];
        $itemId = (int) $proposal['item_id'];
        $context = ProposalStore::decodeJsonField(
            (string) $proposal['analysis_context_json'],
            'analysis_context_json'
        );
        $expiration = $context['expiration_date'] ?? null;
        $expired = is_string($expiration) && $expiration < gmdate('Y-m-d');
        if (in_array($action, ['publish_ready', 'replace_retired_cohort'], true)) {
            $category = $currentValues[$itemId]['category'] ?? null;
            $canonicalCategories = $this->vocabularyData()['vocabularies']['category']['terms'] ?? [];
            if (!is_string($category) || !in_array($category, $canonicalCategories, true)) {
                return $this->jsonError(409, 'proposal_publish_requires_canonical_category');
            }
            if (($context['enrollment_open'] ?? null) === false || $expired) {
                return $this->jsonError(409, 'proposal_publish_course_is_closed_or_expired');
            }
            $this->expectProposalChange($expected, $itemId, 'update', ['is_public' => true]);
            if ($action === 'replace_retired_cohort') {
                $replacedItemId = $context['replaces_item_id'] ?? null;
                if (
                    !is_int($replacedItemId) || $replacedItemId < 1
                    || ($currentValues[$replacedItemId]['lifecycle'] ?? null) !== 'public'
                ) {
                    return $this->jsonError(409, 'proposal_replacement_item_unavailable');
                }
                $this->expectProposalChange($expected, $replacedItemId, 'delete', []);
            }
            return null;
        }
        if ($action === 'unpublish_expired') {
            if (!$expired) {
                return $this->jsonError(409, 'proposal_unpublish_requires_expired_date');
            }
            $this->expectProposalChange($expected, $itemId, 'update', ['is_public' => false]);
            return null;
        }
        if ($action === 'tombstone_closed') {
            if (($context['enrollment_open'] ?? null) !== false && !$expired) {
                return $this->jsonError(409, 'proposal_tombstone_requires_closed_course');
            }
            $tombstoneChange = \DexGrid\Service\LifecyclePolicy::tombstoneClosedChange($itemId);
            $this->expectProposalChange(
                $expected,
                $itemId,
                $tombstoneChange['action'],
                $tombstoneChange['fields']
            );
            $expected[$itemId]['lifecycle_action'] = $tombstoneChange['lifecycle_action'];
            return null;
        }
        return $this->jsonError(400, 'unsupported_proposal_lifecycle');
    }

    private function changesMatchExpected($rawChanges, array $expected): bool
    {
        $actual = [];
        foreach ($rawChanges as $change) {
            if (!is_array($change)) {
                return false;
            }
            $itemId = $change['item_id'] ?? null;
            if (is_string($itemId) && preg_match('/\A[1-9][0-9]*\z/', $itemId)) {
                $itemId = filter_var($itemId, FILTER_VALIDATE_INT);
            }
            if (!is_int($itemId) || $itemId < 1 || isset($actual[$itemId])) {
                return false;
            }
            $fields = $change['fields'] ?? [];
            if ($fields instanceof \stdClass) {
                $fields = get_object_vars($fields);
            }
            if (!is_array($fields)) {
                return false;
            }
            $actual[$itemId] = [
                'action' => $change['action'] ?? 'update',
                'fields' => $fields,
                'lifecycle_action' => $change['lifecycle_action'] ?? null,
            ];
        }
        ksort($actual);
        ksort($expected);
        if (array_keys($actual) !== array_keys($expected)) {
            return false;
        }
        foreach ($expected as $itemId => $change) {
            $actualFields = $actual[$itemId]['fields'] ?? [];
            $expectedFields = $change['fields'];
            ksort($actualFields);
            ksort($expectedFields);
            if (
                ($actual[$itemId]['action'] ?? null) !== $change['action']
                || ($actual[$itemId]['lifecycle_action'] ?? null) !== ($change['lifecycle_action'] ?? null)
                || $actualFields !== $expectedFields
            ) {
                return false;
            }
        }
        return true;
    }

    private function integerParameters(array $values, string $prefix): array
    {
        if (
            count($values) > self::LOADER_MAX_IDS
            || !preg_match('/\A[a-z][a-z0-9_]*\z/', $prefix)
        ) {
            throw new \InvalidArgumentException('Invalid integer parameter set.');
        }
        $placeholders = [];
        $params = [];
        $types = [];
        foreach (array_values($values) as $index => $value) {
            $id = filter_var($value, FILTER_VALIDATE_INT);
            if ($id === false || $id < 1) {
                throw new \InvalidArgumentException('Invalid integer parameter value.');
            }
            $key = $prefix . '_' . $index;
            $placeholders[] = ':' . $key;
            $params[$key] = $id;
            $types[$key] = ParameterType::INTEGER;
        }
        return [$placeholders, $params, $types];
    }

    private function readCurrentProposalValues(array $proposals): array
    {
        $itemIds = [];
        foreach ($proposals as $proposal) {
            $itemIds[] = (int) $proposal['item_id'];
            if ($proposal['proposal_kind'] === 'lifecycle' && $proposal['proposed_value'] === 'replace_retired_cohort') {
                $context = ProposalStore::decodeJsonField(
                    (string) $proposal['analysis_context_json'],
                    'analysis_context_json'
                );
                $oldId = $context['replaces_item_id'] ?? null;
                if (is_int($oldId) && $oldId > 0) {
                    $itemIds[] = $oldId;
                }
            }
        }
        $itemIds = array_values(array_unique(array_filter($itemIds, static fn ($id) => $id > 0)));
        if (!$itemIds) {
            return [];
        }
        [$placeholders, $params, $types] = $this->integerParameters($itemIds, 'proposal_current_item');
        $select = [
            'r.id',
            'r.is_public',
            $this->valueExpression([$this->propertyId('category')]) . ' AS category',
            $this->valueExpression([$this->propertyId('level')]) . ' AS level',
            $this->valueExpression([
                $this->propertyId('description'),
                $this->propertyId('description_dc'),
            ]) . ' AS description',
        ];
        $params['item_type'] = 'Omeka\\Entity\\Item';
        $params['resource_class_id'] = $this->resourceClassId();
        $types['item_type'] = ParameterType::STRING;
        $types['resource_class_id'] = ParameterType::INTEGER;
        $rows = $this->connection->executeQuery(
            'SELECT ' . implode(', ', $select) . ' FROM resource r '
            . 'WHERE r.resource_type=:item_type AND r.resource_class_id=:resource_class_id '
            . 'AND r.id IN (' . implode(', ', $placeholders) . ')',
            $params,
            $types
        )->fetchAllAssociative();
        $currentValues = [];
        foreach ($rows as $row) {
            $itemId = (int) $row['id'];
            $currentValues[$itemId] = [
                'lifecycle' => (bool) $row['is_public'] ? 'public' : 'private',
                'category' => (string) $row['category'],
                'level' => (string) $row['level'],
                'description' => (string) $row['description'],
            ];
        }
        return $currentValues;
    }

    private function proposalAppliedInBatch(array $proposal, array $changes): bool
    {
        $itemId = (int) $proposal['item_id'];
        $action = (string) $proposal['proposed_value'];
        $rowFor = static function (int $id) use ($changes): ?array {
            foreach ($changes as $change) {
                if (is_array($change) && (int) ($change['item_id'] ?? 0) === $id) {
                    return $change;
                }
            }
            return null;
        };
        $row = $rowFor($itemId);
        if ($proposal['proposal_kind'] === 'field') {
            return is_array($row)
                && !empty($row['applied'])
                && ($row['action'] ?? null) === 'update'
                && in_array($proposal['field_name'], $row['fields'] ?? [], true);
        }
        if ($action === 'tombstone_closed') {
            return is_array($row)
                && !empty($row['applied'])
                && empty($row['error'])
                && ($row['action'] ?? null) === 'update'
                && ($row['lifecycle_action'] ?? null) === 'tombstone_closed'
                && in_array('is_public', $row['fields'] ?? [], true);
        }
        if (in_array($action, ['publish_ready', 'unpublish_expired'], true)) {
            return is_array($row)
                && !empty($row['applied'])
                && ($row['action'] ?? null) === 'update'
                && in_array('is_public', $row['fields'] ?? [], true);
        }
        if ($action === 'replace_retired_cohort') {
            $context = ProposalStore::decodeJsonField(
                (string) $proposal['analysis_context_json'],
                'analysis_context_json'
            );
            $oldId = $context['replaces_item_id'] ?? null;
            $oldRow = is_int($oldId) ? $rowFor($oldId) : null;
            return is_array($row)
                && !empty($row['applied'])
                && ($row['action'] ?? null) === 'update'
                && in_array('is_public', $row['fields'] ?? [], true)
                && is_array($oldRow)
                && !empty($oldRow['applied'])
                && ($oldRow['action'] ?? null) === 'delete';
        }
        return false;
    }

    private function proposalMatchesCurrentValue(array $proposal, array $currentValues): bool
    {
        $current = $currentValues[(int) $proposal['item_id']] ?? null;
        if ($proposal['proposal_kind'] === 'field') {
            $fieldValue = $current[$proposal['field_name']] ?? null;
            return $fieldValue !== null
                && hash_equals((string) $proposal['proposed_hash'], ProposalStore::normHash($fieldValue));
        }
        $action = (string) $proposal['proposed_value'];
        $itemId = (int) $proposal['item_id'];
        if ($action === 'publish_ready') {
            return ($current['lifecycle'] ?? null) === 'public';
        }
        if ($action === 'unpublish_expired') {
            return ($current['lifecycle'] ?? null) === 'private';
        }
        if ($action === 'tombstone_closed') {
            return ($current['lifecycle'] ?? null) === 'private';
        }
        if ($action === 'replace_retired_cohort') {
            $context = ProposalStore::decodeJsonField(
                (string) $proposal['analysis_context_json'],
                'analysis_context_json'
            );
            $oldId = $context['replaces_item_id'] ?? null;
            return ($current['lifecycle'] ?? null) === 'public'
                && is_int($oldId)
                && !isset($currentValues[$oldId]);
        }
        return false;
    }

    private function findRunnerBatch($response, string $batchId): ?array
    {
        if (
            !$response instanceof JsonModel
            || $this->getResponse()->getStatusCode() !== 200
            || !is_array($response->getVariable('batches'))
        ) {
            return null;
        }
        foreach ($response->getVariable('batches') as $batch) {
            if (is_array($batch) && ($batch['batch_id'] ?? null) === $batchId) {
                return $batch;
            }
        }
        return null;
    }

    private function completeProposalUndo(array $request): JsonModel
    {
        $proposalId = filter_var($request['proposal_id'] ?? null, FILTER_VALIDATE_INT);
        $jobId = $request['job_id'] ?? null;
        if (
            !$proposalId || $proposalId < 1 || !is_string($jobId)
            || !preg_match('/\A[a-f0-9]{32}\z/', $jobId)
        ) {
            return $this->jsonError(400, 'invalid_proposal_undo_request');
        }
        $proposal = $this->proposalStore->find($proposalId);
        if (!$proposal || $proposal['status'] !== 'applied' || !is_string($proposal['apply_group_id'])) {
            return $this->jsonError(409, 'proposal_undo_unavailable');
        }
        $job = $this->callRunner('/dexgrid/jobs/' . $jobId, null, 200);
        $result = $job instanceof JsonModel ? $job->getVariable('result') : null;
        if (
            !$job instanceof JsonModel
            || $this->getResponse()->getStatusCode() !== 200
            || $job->getVariable('type') !== 'dexgrid_rollback'
            || $job->getVariable('status') !== 'done'
            || !is_array($result)
            || ($result['batch_id'] ?? null) !== $proposal['apply_group_id']
            || ($result['status'] ?? null) !== 'complete'
        ) {
            return $this->jsonError(409, 'proposal_undo_incomplete');
        }
        $dismissed = $this->proposalStore->markGroupUndone($proposal['apply_group_id']);
        return new JsonModel(['dismissed' => $dismissed, 'apply_group_id' => $proposal['apply_group_id']]);
    }

    private function activeItemListConflictResponse($rawChanges, bool $allowBreak): ?JsonModel
    {
        if ($allowBreak || !is_array($rawChanges)) {
            return null;
        }
        try {
            if (!\DexGrid\Service\LifecyclePolicy::privateTransitionItemIds($rawChanges)) {
                return null;
            }
            $conflicts = \DexGrid\Service\LifecyclePolicy::publicItemListConflicts(
                $this->connection,
                $rawChanges,
                $this->itemListClassId(),
                [$this->propertyId('itemlist_haspart'), $this->propertyId('itemlist_element')],
                false
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->jsonError(400, 'invalid_request');
        } catch (\Doctrine\DBAL\Exception | \RuntimeException $exception) {
            error_log('DexGrid ItemList protection failed: ' . get_class($exception));
            return $this->jsonError(503, 'active_itemlist_protection_unavailable');
        }
        if (!$conflicts) {
            return null;
        }
        $affected = [];
        foreach ($conflicts as $itemId => $lists) {
            foreach ($lists as $list) {
                $affected[] = [
                    'item_id' => (int) $itemId,
                    'itemlist_id' => $list['id'],
                    'title' => $list['title'] !== '' ? $list['title'] : '(Ruta sin título)',
                ];
            }
        }
        $first = $affected[0];
        $model = $this->jsonError(409, 'active_public_itemlist_break_blocked');
        $model->setVariable('message', sprintf(
            'El curso %d pertenece a la ruta pública «%s» (ID %d).',
            $first['item_id'],
            $first['title'],
            $first['itemlist_id']
        ));
        $model->setVariable('itemlists', $affected);
        return $model;
    }

    private function hasUnverifiedLifecycleMarker($rawChanges): bool
    {
        if (!is_array($rawChanges)) {
            return false;
        }
        foreach ($rawChanges as $change) {
            if (is_array($change) && array_key_exists('lifecycle_action', $change)) {
                return true;
            }
        }
        return false;
    }

    private function runnerPost(string $path, int $successStatus, ?callable $preflight = null)
    {
        if (!$this->authorized()) {
            return $this->forbidden();
        }
        $request = $this->readPost();
        if ($request === null) {
            return $this->jsonError(400, 'invalid_request');
        }
        if (!$this->validCsrf()) {
            return $this->jsonError(403, 'csrf_token_invalid');
        }
        $mappingError = $this->mappingErrorResponse();
        if ($mappingError) {
            return $mappingError;
        }
        if ($preflight !== null) {
            $preflightError = $preflight($request);
            if ($preflightError) {
                return $preflightError;
            }
        }
        return $this->callRunner($path, $request, $successStatus);
    }

    private function mappingErrorResponse(): ?JsonModel
    {
        try {
            $this->resolveRequiredMappings();
            return null;
        } catch (\Doctrine\DBAL\Exception | \RuntimeException $exception) {
            error_log('DexGrid required RDF mappings are unavailable: ' . $exception->getMessage());
            return $this->jsonError(503, 'required_schema_unavailable');
        }
    }

    private function authorized(): bool
    {
        $identity = $this->identity();
        return $identity
            && method_exists($identity, 'getRole')
            && in_array($identity->getRole(), ['global_admin', 'site_admin'], true);
    }

    private function validCsrf(): bool
    {
        $token = $this->getRequest()->getHeaders()->get('X-Csrf-Token');
        $value = $token ? $token->getFieldValue() : '';
        if ($value === '') {
            $value = (string) $this->params()->fromPost('csrf', '');
        }
        return $this->csrfElement()->getCsrfValidator()->isValid($value);
    }

    private function csrfElement(): Csrf
    {
        $csrf = new Csrf('dexgrid_csrf');
        $csrf->setCsrfValidatorOptions(['timeout' => 7200]);
        return $csrf;
    }

    private function vocabularyData(): array
    {
        $this->resolveRequiredMappings();
        $result = [];
        foreach ($this->customVocabularies as $key => $vocab) {
            $terms = json_decode($vocab['terms'] ?? '[]', true);
            if (!is_array($terms) || !array_is_list($terms)) {
                throw new \RuntimeException('Invalid custom vocabulary data.');
            }
            $result[$key] = [
                'id' => (int) $vocab['id'],
                'label' => $vocab['label'],
                'terms' => array_values(array_filter($terms, 'is_string')),
            ];
        }
        $isFreeProperty = $this->propertyId('is_free');
        $filterValues = $this->connection->executeQuery(
            'SELECT DISTINCT v.property_id, v.value FROM value v '
            . 'INNER JOIN resource r ON r.id = v.resource_id '
            . 'WHERE r.resource_type = :item_type AND r.resource_class_id = :resource_class_id '
            . 'AND v.property_id IN (:provider_property, :language_property, :is_free_property) '
            . 'AND v.type = :literal_type AND v.value <> "" ORDER BY v.value',
            [
                'item_type' => 'Omeka\\Entity\\Item',
                'resource_class_id' => $this->resourceClassId(),
                'provider_property' => $this->propertyId('provider'),
                'language_property' => $this->propertyId('language'),
                'is_free_property' => $isFreeProperty,
                'literal_type' => 'literal',
            ]
        )->fetchAllAssociative();
        $options = ['provider' => [], 'language' => [], 'is_free' => []];
        $propertyKeys = [
            $this->propertyId('provider') => 'provider',
            $this->propertyId('language') => 'language',
            $isFreeProperty => 'is_free',
        ];
        foreach ($filterValues as $filterValue) {
            $propertyId = (int) $filterValue['property_id'];
            $key = $propertyKeys[$propertyId] ?? throw new \RuntimeException('Unexpected filter property.');
            $options[$key][] = $filterValue['value'];
        }
        $thumbnailValues = $this->connection->executeQuery(
            'SELECT DISTINCT CASE WHEN r.thumbnail_id IS NULL THEN :no ELSE :yes END AS value '
            . 'FROM resource r WHERE r.resource_type = :item_type AND r.resource_class_id = :resource_class_id',
            [
                'no' => '0',
                'yes' => '1',
                'item_type' => 'Omeka\\Entity\\Item',
                'resource_class_id' => $this->resourceClassId(),
            ]
        )->fetchFirstColumn();
        $options['visibility'] = ['public', 'private'];
        $options['has_thumbnail'] = array_values(array_map('strval', $thumbnailValues));
        return ['vocabularies' => $result, 'options' => $options];
    }

    private function iniSizeBytes(string $value): int
    {
        if (!preg_match('/\A\s*([0-9]+)\s*([KMG]?)\s*\z/i', $value, $matches)) {
            return 0;
        }
        $power = match (strtoupper($matches[2])) {
            'K' => 1,
            'M' => 2,
            'G' => 3,
            default => 0,
        };
        return (int) $matches[1] * (1024 ** $power);
    }

    private function loaderSelectedFields($value): array
    {
        if ($value === null || $value === '') {
            return array_keys(self::LOADER_FIELD_LABELS);
        }
        if (is_string($value)) {
            try {
                $value = json_decode($value, true, 8, JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                throw new \InvalidArgumentException('La selección de columnas del Loader no es válida.');
            }
        }
        if (!is_array($value) || !array_is_list($value) || count($value) > count(self::LOADER_FIELD_LABELS)) {
            throw new \InvalidArgumentException('La selección de columnas del Loader no es válida.');
        }
        foreach ($value as $field) {
            if (!is_string($field) || !array_key_exists($field, self::LOADER_FIELD_LABELS)) {
                throw new \InvalidArgumentException('La selección de columnas del Loader no es válida.');
            }
        }
        return array_values(array_unique($value));
    }

    private function parseLoaderCsv(string $raw, bool $ignoreEmpty, array $selectedFields): array
    {
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }
        $encoding = 'UTF-8';
        if (!mb_check_encoding($raw, 'UTF-8')) {
            $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
            $encoding = 'Windows-1252';
        }
        if (!mb_check_encoding($raw, 'UTF-8')) {
            throw new \InvalidArgumentException('El CSV no pudo convertirse a UTF-8.');
        }
        $raw = preg_replace('/\r(?!\n)/', "\n", $raw);
        if (!is_string($raw) || $raw === '') {
            throw new \InvalidArgumentException('El CSV está vacío.');
        }
        $delimiter = $this->detectLoaderDelimiter($raw);
        $stream = fopen('php://temp/maxmemory:8388608', 'w+b');
        if ($stream === false) {
            throw new \RuntimeException('Loader temporary stream is unavailable.');
        }
        try {
            if (fwrite($stream, $raw) !== strlen($raw) || !rewind($stream)) {
                throw new \RuntimeException('Loader temporary stream could not be prepared.');
            }
            $headers = fgetcsv($stream, null, $delimiter, '"', '');
            if (!is_array($headers) || !$headers) {
                throw new \InvalidArgumentException('El CSV no contiene una cabecera válida.');
            }
            $aliases = [
                'id' => 'id',
                'estado' => 'is_public',
                'visibilidad' => 'is_public',
                'is_public' => 'is_public',
                'visibility' => 'is_public',
                'título' => 'title',
                'titulo' => 'title',
                'title' => 'title',
                'categoría' => 'category',
                'categoria' => 'category',
                'category' => 'category',
                'nivel' => 'level',
                'level' => 'level',
                'credencial' => 'credential',
                'credential' => 'credential',
                'idioma' => 'language',
                'language' => 'language',
                'duración' => 'duration',
                'duracion' => 'duration',
                'duration' => 'duration',
                'keywords' => 'keywords',
                'descripción' => 'description',
                'descripcion' => 'description',
                'description' => 'description',
            ];
            $informationalHeaders = [
                'proveedor', 'provider', 'url fuente', 'source_url', 'slug',
                'long. descripción', 'long. descripcion', 'description_length',
                'n.º keywords', 'nº keywords', 'keywords_count', 'editor',
                'acceso gratuito', 'is_free', 'miniatura', 'has_thumbnail',
                'creado', 'created', 'modificado', 'modified', 'enlaces', 'links',
            ];
            $headerIndexes = [];
            $ignoredColumns = [];
            $idIndex = null;
            foreach ($headers as $index => $header) {
                $normalized = mb_strtolower(trim((string) $header), 'UTF-8');
                if ($normalized === 'id') {
                    if ($idIndex !== null) {
                        throw new \InvalidArgumentException('La cabecera ID aparece más de una vez.');
                    }
                    $idIndex = $index;
                    continue;
                }
                if (isset($aliases[$normalized])) {
                    $field = $aliases[$normalized];
                    if (isset($headerIndexes[$field])) {
                        throw new \InvalidArgumentException('Una columna editable aparece más de una vez.');
                    }
                    $headerIndexes[$field] = $index;
                    continue;
                }
                $label = trim((string) $header);
                $ignoredColumns[] = $label !== '' ? $label : '(cabecera vacía)';
            }
            if ($idIndex === null) {
                throw new \InvalidArgumentException('El CSV debe incluir una columna ID.');
            }
            $detectedFields = array_values(array_intersect(
                array_keys(self::LOADER_FIELD_LABELS),
                array_keys($headerIndexes)
            ));
            if (!$detectedFields) {
                throw new \InvalidArgumentException('El CSV debe incluir ID y al menos una columna editable reconocida.');
            }
            $activeFields = array_values(array_intersect($detectedFields, $selectedFields));
            if (!$activeFields) {
                throw new \InvalidArgumentException('Selecciona al menos una columna editable incluida en el CSV.');
            }

            $rowsById = [];
            $rowsRead = 0;
            $ignoredEmptyCells = 0;
            $warnings = [];
            $duplicateIds = [];
            while (($row = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
                if ($row === [null] || $row === []) {
                    continue;
                }
                $rowsRead++;
                if ($rowsRead > self::LOADER_MAX_ROWS) {
                    throw new \InvalidArgumentException('El CSV supera el máximo de 50.000 filas de datos.');
                }
                $rawId = trim((string) ($row[$idIndex] ?? ''));
                if (!ctype_digit($rawId) || (int) $rawId < 1 || (int) $rawId > 2147483647) {
                    $warnings[] = "Se ignoró la fila {$rowsRead}: ID vacío o no válido.";
                    continue;
                }
                $id = (int) $rawId;
                if (!isset($rowsById[$id])) {
                    if (count($rowsById) >= self::LOADER_MAX_IDS) {
                        throw new \InvalidArgumentException('El CSV supera el máximo de 50.000 cursos por lote.');
                    }
                    $rowsById[$id] = ['fields' => []];
                } else {
                    $duplicateIds[$id] = true;
                }
                foreach ($activeFields as $field) {
                    $cell = (string) ($row[$headerIndexes[$field]] ?? '');
                    $marker = strtoupper(trim($cell));
                    $isClearMarker = in_array($marker, ['__VACIAR__', '__CLEAR__'], true);
                    if (trim($cell) === '' && !$isClearMarker && $ignoreEmpty) {
                        $ignoredEmptyCells++;
                        continue;
                    }
                    if ($field === 'is_public') {
                        $value = $this->loaderVisibilityValue($cell, $isClearMarker, $rowsRead);
                    } elseif ($isClearMarker || trim($cell) === '') {
                        $value = $field === 'keywords' ? [] : '';
                    } elseif ($field === 'keywords') {
                        $value = array_values(array_filter(
                            array_map('trim', explode(';', $cell)),
                            static fn ($keyword) => $keyword !== ''
                        ));
                    } else {
                        $value = $field === 'description' ? $cell : trim($cell);
                    }
                    $rowsById[$id]['fields'][$field] = $value;
                }
            }
            foreach (array_keys($duplicateIds) as $duplicateId) {
                $warnings[] = "El ID {$duplicateId} aparece repetido; prevalecen los últimos valores no vacíos.";
            }
            if ($rowsRead === 0) {
                throw new \InvalidArgumentException('El CSV no contiene filas de datos.');
            }
            if ($encoding !== 'UTF-8') {
                $warnings[] = 'El archivo no era UTF-8; se convirtió desde Windows-1252.';
            }
            if (count($ignoredColumns)) {
                $warnings[] = 'Se ignoraron columnas no editables o desconocidas.';
            }

            $items = $this->loaderItemsById(array_keys($rowsById));
            $unknownIds = [];
            $changes = [];
            $unchangedCourses = 0;
            foreach ($rowsById as $id => $record) {
                if (!isset($items[$id])) {
                    $unknownIds[] = (int) $id;
                    continue;
                }
                $item = $items[$id];
                $fields = [];
                $before = [];
                foreach ($record['fields'] as $field => $value) {
                    $current = match ($field) {
                        'is_public' => (bool) $item['is_public'],
                        'keywords' => array_values(array_map('strval', $item['keywords'])),
                        default => (string) $item[$field],
                    };
                    if ($current !== $value) {
                        $fields[$field] = $value;
                        $before[$field] = $current;
                    }
                }
                if ($fields) {
                    $changes[] = [
                        'id' => (int) $id,
                        'title' => (string) $item['title'],
                        'fields' => $fields,
                        'before' => $before,
                    ];
                } else {
                    $unchangedCourses++;
                }
            }
            if ($unknownIds) {
                $warnings[] = 'Hay IDs que no corresponden a cursos existentes; se excluyeron del carrito.';
            }
            return [
                'detected_editable_fields' => array_map(
                    static fn ($field) => ['field' => $field, 'label' => self::LOADER_FIELD_LABELS[$field]],
                    $detectedFields
                ),
                'summary' => [
                    'delimiter' => $delimiter,
                    'encoding' => $encoding,
                    'rows_read' => $rowsRead,
                    'matched_ids' => count($items),
                    'changed_courses' => count($changes),
                    'unchanged_courses' => $unchangedCourses,
                    'ignored_empty_cells' => $ignoredEmptyCells,
                    'unknown_ids' => $unknownIds,
                    'ignored_columns' => $ignoredColumns,
                    'warnings' => array_values(array_unique($warnings)),
                ],
                'changes' => $changes,
            ];
        } finally {
            fclose($stream);
        }
    }

    private function detectLoaderDelimiter(string $raw): string
    {
        $firstRecord = '';
        $quoted = false;
        $length = strlen($raw);
        for ($index = 0; $index < $length; $index++) {
            $character = $raw[$index];
            if ($character === '"') {
                if ($quoted && ($raw[$index + 1] ?? '') === '"') {
                    $firstRecord .= '""';
                    $index++;
                    continue;
                }
                $quoted = !$quoted;
            }
            if (!$quoted && ($character === "\r" || $character === "\n")) {
                break;
            }
            $firstRecord .= $character;
        }
        $counts = [];
        foreach ([',', ';', "\t"] as $delimiter) {
            $quoted = false;
            $count = 0;
            $length = strlen($firstRecord);
            for ($index = 0; $index < $length; $index++) {
                $character = $firstRecord[$index];
                if ($character === '"') {
                    if ($quoted && ($firstRecord[$index + 1] ?? '') === '"') {
                        $index++;
                        continue;
                    }
                    $quoted = !$quoted;
                } elseif (!$quoted && $character === $delimiter) {
                    $count++;
                }
            }
            $counts[$delimiter] = $count;
        }
        arsort($counts);
        $delimiter = array_key_first($counts);
        if ($delimiter === null || $counts[$delimiter] < 1) {
            throw new \InvalidArgumentException('No se pudo detectar el separador del CSV (coma, punto y coma o tabulador).');
        }
        return $delimiter;
    }

    private function loaderVisibilityValue(string $value, bool $clearMarker, int $row): bool
    {
        if ($clearMarker || trim($value) === '') {
            throw new \InvalidArgumentException("La visibilidad no se puede vaciar (fila {$row}).");
        }
        return match (mb_strtolower(trim($value), 'UTF-8')) {
            '1', 'true', 'yes', 'sí', 'si', 'public', 'público', 'publico', 'visible' => true,
            '0', 'false', 'no', 'private', 'privado', 'borrador', 'draft' => false,
            default => throw new \InvalidArgumentException("Valor de visibilidad no reconocido en la fila {$row}."),
        };
    }

    private function loaderItemsById(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        if (count($ids) > self::LOADER_MAX_IDS) {
            throw new \InvalidArgumentException('El CSV supera el máximo de 50.000 cursos por lote.');
        }
        if ($this->connection->getTransactionNestingLevel() !== 0) {
            throw new \RuntimeException('Loader cannot start inside another transaction.');
        }
        $this->resolveRequiredMappings();
        $expressions = $this->itemExpressions(
            $this->propertyId('publisher'),
            $this->propertyId('is_free')
        );
        $this->connection->executeStatement('SET TRANSACTION READ ONLY');
        $this->connection->beginTransaction();
        try {
            $items = [];
            foreach (array_chunk($ids, 500) as $chunkIndex => $chunk) {
                $params = ['item_type' => 'Omeka\\Entity\\Item'];
                $types = [];
                $placeholders = [];
                foreach (array_values($chunk) as $index => $id) {
                    $key = 'loader_id_' . $chunkIndex . '_' . $index;
                    $placeholders[] = ':' . $key;
                    $params[$key] = (int) $id;
                    $types[$key] = ParameterType::INTEGER;
                }
                $rows = $this->connection->executeQuery(
                    'SELECT r.id, r.is_public, r.created, r.modified, r.thumbnail_id, r.owner_id, '
                    . 'u.name AS editor, ' . $expressions['title'] . ' AS effective_title, '
                    . $expressions['description'] . ' AS effective_description, '
                    . $expressions['description_length'] . ' AS description_length, '
                    . $expressions['keywords_count'] . ' AS keywords_count, '
                    . $expressions['publisher'] . ' AS publisher, '
                    . $expressions['is_free'] . ' AS is_free '
                    . 'FROM resource r LEFT JOIN `user` u ON u.id=r.owner_id '
                    . 'WHERE r.resource_type=:item_type AND r.resource_class_id=:resource_class_id '
                    . 'AND r.id IN (' . implode(', ', $placeholders) . ')',
                    $params + ['resource_class_id' => $this->resourceClassId()],
                    $types
                )->fetchAllAssociative();
                foreach ($this->hydrateItems($rows) as $item) {
                    $items[(int) $item['id']] = $item;
                }
            }
            $this->connection->commit();
            return $items;
        } catch (\Throwable $exception) {
            if ($this->connection->getTransactionNestingLevel() > 0) {
                $this->connection->rollBack();
            }
            throw $exception;
        }
    }

    private function readPost(): ?array
    {
        if (!$this->getRequest()->isPost()) {
            return null;
        }
        $data = json_decode($this->getRequest()->getContent());
        if ($data instanceof \stdClass) {
            $normalized = [];
            foreach ($data as $key => $value) {
                $normalized[$key] = $this->preserveEmptyJsonObjects($value);
            }
            return $normalized;
        }
        return is_array($data) ? $this->preserveEmptyJsonObjects($data) : null;
    }

    private function preserveEmptyJsonObjects($value)
    {
        if ($value instanceof \stdClass) {
            $properties = get_object_vars($value);
            if (!$properties) {
                return new \stdClass();
            }
            foreach ($properties as $key => $property) {
                $value->{$key} = $this->preserveEmptyJsonObjects($property);
            }
            return (array) $value;
        }
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = $this->preserveEmptyJsonObjects($item);
            }
        }
        return $value;
    }

    private function callRunner(string $path, ?array $body, int $expectedStatus)
    {
        $handle = curl_init('http://localhost' . $path);
        if ($handle === false) {
            return $this->jsonError(503, 'runner_unavailable');
        }
        $options = [
            CURLOPT_UNIX_SOCKET_PATH => $this->socketPath,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => 1000,
            CURLOPT_TIMEOUT => $path === '/dexgrid/dry-run' ? 120 : 5,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ];
        if ($body !== null) {
            $encoded = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded === false) {
                curl_close($handle);
                return $this->jsonError(400, 'invalid_json');
            }
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $encoded;
            $options[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
        } else {
            $options[CURLOPT_HTTPGET] = true;
        }
        curl_setopt_array($handle, $options);
        $response = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_errno($handle);
        curl_close($handle);
        if (!is_string($response) || $error !== 0) {
            return $this->jsonError(503, 'runner_unavailable');
        }
        $decoded = json_decode($response, true);
        if (!is_array($decoded)) {
            return $this->jsonError(502, 'runner_invalid_response');
        }
        if ($status !== $expectedStatus) {
            return $this->jsonError($status >= 400 ? $status : 502, $decoded['error'] ?? 'runner_request_failed');
        }
        return new JsonModel($decoded);
    }

    private function queryItems(array $query): array
    {
        $this->resolveRequiredMappings();
        $this->proposalStore->ensureSchema();
        $pendingProposalCount = $this->pendingProposalCourseCount();
        $page = filter_var($query['page'] ?? 1, FILTER_VALIDATE_INT);
        $perPage = filter_var($query['per_page'] ?? 50, FILTER_VALIDATE_INT);
        if (!$page || $page < 1 || !in_array($perPage, [50, 100, 250], true)) {
            throw new \InvalidArgumentException('Invalid page size.');
        }
        $plan = $this->buildQueryPlan($query);
        if ($plan['empty_cart']) {
            return [
                'data' => [],
                'last_page' => 1,
                'last_row' => 0,
                'total' => 0,
                'quality' => ['pending_proposals' => $pendingProposalCount],
            ];
        }
        $qualitySql = $this->qualityConditions();
        $statsSql = [];
        foreach ($qualitySql as $name => $condition) {
            $statsSql[] = "SUM($condition) AS `$name`";
        }
        $statsSql[] = 'COUNT(*) AS total';
        $stats = $this->cachedStats(
            $statsSql,
            ['r.resource_type = :item_type', 'r.resource_class_id = :resource_class_id'],
            [
                'item_type' => 'Omeka\\Entity\\Item',
                'resource_class_id' => $this->resourceClassId(),
            ]
        );
        $hasDropdownFilters = false;
        foreach (['category', 'provider', 'level', 'credential', 'language', 'visibility', 'proposal_filter'] as $filter) {
            if ($this->queryString($query, $filter, 190) !== '') {
                $hasDropdownFilters = true;
                break;
            }
        }
        $quality = $this->queryString($query, 'quality', 40);
        $canUseQualityTotal = !$hasDropdownFilters
            && $this->queryString($query, 'search', 160) === ''
            && $this->queryString($query, 'only_cart', 1) !== '1'
            && $this->queryString($query, 'changed_only', 1) === ''
            && $this->queryString($query, 'proposal_filter', 40) === ''
            && $this->queryString($query, 'filters_json', 12000) === '';
        $qualityCountKey = $quality === '' || $quality === 'all' ? 'total' : $quality;
        $total = $canUseQualityTotal
            ? (int) ($stats[$qualityCountKey] ?? 0)
            : (int) $this->connection->executeQuery(
                'SELECT COUNT(*) FROM resource r WHERE ' . $plan['where_sql'],
                $plan['params'],
                $plan['types']
            )->fetchOne();
        $pageRows = $this->fetchResourceRows($plan, $perPage, ($page - 1) * $perPage);
        $items = $this->attachAuditSignals(
            $this->attachProposals($this->hydrateItems($pageRows))
        );
        return [
            'data' => $items,
            'last_page' => max(1, (int) ceil($total / $perPage)),
            'last_row' => $total,
            'total' => $total,
            'quality' => ['total' => (int) ($stats['total'] ?? 0)]
                + array_map('intval', array_intersect_key($stats, $qualitySql))
                + ['pending_proposals' => $pendingProposalCount],
        ];
    }

    private function pendingProposalCourseCount(): int
    {
        return (int) $this->connection->executeQuery(
            'SELECT COUNT(DISTINCT p.item_id) FROM dexgrid_ai_proposals p '
            . 'INNER JOIN resource r ON r.id=p.item_id '
            . 'WHERE p.status=:status AND r.resource_type=:item_type '
            . 'AND r.resource_class_id=:resource_class_id',
            [
                'status' => 'pending',
                'item_type' => 'Omeka\\Entity\\Item',
                'resource_class_id' => $this->resourceClassId(),
            ],
            ['resource_class_id' => ParameterType::INTEGER]
        )->fetchOne();
    }

    private function buildQueryPlan(array $query): array
    {
        $where = [
            'r.resource_type = :item_type',
            'r.resource_class_id = :resource_class_id',
        ];
        $params = [
            'item_type' => 'Omeka\\Entity\\Item',
            'resource_class_id' => $this->resourceClassId(),
        ];
        $types = [];
        $onlyCart = $this->queryString($query, 'only_cart', 1);
        if ($onlyCart !== '' && $onlyCart !== '1') {
            throw new \InvalidArgumentException('Invalid cart filter.');
        }
        if ($onlyCart === '1') {
            $rawCartIds = $this->queryString($query, 'cart_ids', self::FILTER_IDS_MAX_CHARS);
            if ($rawCartIds === '') {
                return ['empty_cart' => true];
            }
            $parts = explode(',', $rawCartIds);
            if (
                count($parts) > self::LOADER_MAX_IDS
                || array_filter(
                    $parts,
                    static fn ($id) => !ctype_digit($id) || (int) $id < 1 || (int) $id > 2147483647
                )
            ) {
                throw new \InvalidArgumentException('Invalid cart rows.');
            }
            $cartIds = array_values(array_unique(array_map('intval', $parts)));
            if (!$cartIds) {
                return ['empty_cart' => true];
            }
            $placeholders = [];
            foreach ($cartIds as $index => $cartId) {
                $key = 'cart_id_' . $index;
                $placeholders[] = ':' . $key;
                $params[$key] = $cartId;
                $types[$key] = ParameterType::INTEGER;
            }
            $where[] = 'r.id IN (' . implode(', ', $placeholders) . ')';
        }

        $filters = [
            'category' => ['property_id' => $this->propertyId('category'), 'type' => $this->customVocabularyType('category')],
            'provider' => ['property_id' => $this->propertyId('provider'), 'type' => 'literal'],
            'level' => ['property_id' => $this->propertyId('level'), 'type' => $this->customVocabularyType('level')],
            'credential' => ['property_id' => $this->propertyId('credential'), 'type' => $this->customVocabularyType('credential')],
            'language' => ['property_id' => $this->propertyId('language'), 'type' => 'literal'],
        ];
        foreach ($filters as $name => $filter) {
            $value = $this->queryString($query, $name, 190);
            if ($value === '') {
                continue;
            }
            if ($name === 'language') {
                if (!preg_match('/\A[a-z]{2,3}\z/i', $value)) {
                    throw new \InvalidArgumentException('Invalid language filter.');
                }
                $value = strtolower($value);
            }
            $key = 'f_' . $name;
            $filterValue = $name === 'language' ? 'LOWER(vf.value)' : 'vf.value';
            $where[] = "EXISTS (SELECT 1 FROM value vf WHERE vf.resource_id=r.id AND vf.property_id={$filter['property_id']} AND vf.type='{$filter['type']}' AND {$filterValue}=:$key)";
            $params[$key] = $value;
        }
        $visibility = $this->queryString($query, 'visibility', 10);
        if ($visibility !== '') {
            if (!in_array($visibility, ['public', 'private'], true)) {
                throw new \InvalidArgumentException('Invalid visibility.');
            }
            $where[] = 'r.is_public = :visibility';
            $params['visibility'] = $visibility === 'public' ? 1 : 0;
            $types['visibility'] = ParameterType::INTEGER;
        }

        $proposalFilter = $this->queryString($query, 'proposal_filter', 40);
        if ($proposalFilter !== '') {
            $proposalConditions = [
                'all' => "p.status='pending'",
                'confidence_high' => "p.status='pending' AND p.confidence='alta'",
                'fill_empty' => "p.status='pending' AND p.proposal_kind='field' "
                    . "AND p.field_name IN ('category','level','description') "
                    . "AND TRIM(COALESCE(p.current_value,''))=''",
                'reclassify' => "p.status='pending' AND p.proposal_kind='field' "
                    . "AND p.field_name='category' AND TRIM(COALESCE(p.current_value,''))<>''",
                'promo_trim' => "p.status='pending' AND p.proposal_kind='field' "
                    . "AND p.field_name='description' "
                    . "AND CHAR_LENGTH(p.proposed_value)<CHAR_LENGTH(COALESCE(p.current_value,''))",
                'ready_to_publish' => "p.status='pending' AND p.proposal_kind='lifecycle' "
                    . "AND p.proposed_value='publish_ready'",
                'closed_expired' => "p.status='pending' AND p.proposal_kind='lifecycle' "
                    . "AND p.proposed_value IN ('tombstone_closed','unpublish_expired')",
                'replacement' => "p.status='pending' AND p.proposal_kind='lifecycle' "
                    . "AND p.proposed_value='replace_retired_cohort'",
                'category_consensus' => $this->categoryConsensusSqlCondition(true),
                'category_divergent' => $this->categoryConsensusSqlCondition(false),
            ];
            if (!isset($proposalConditions[$proposalFilter])) {
                throw new \InvalidArgumentException('Invalid proposal filter.');
            }
            $where[] = 'EXISTS (SELECT 1 FROM dexgrid_ai_proposals p '
                . 'WHERE p.item_id=r.id AND ' . $proposalConditions[$proposalFilter] . ')';
        }

        $search = trim($this->queryString($query, 'search', 160));
        if ($search !== '') {
            $searchIds = implode(',', [
                $this->propertyId('title'), $this->propertyId('title_dc'),
                $this->propertyId('description'), $this->propertyId('keywords'),
                $this->propertyId('source_url'), $this->propertyId('slug'),
                $this->propertyId('canonical'),
            ]);
            $where[] = "(r.id = :search_id OR EXISTS (SELECT 1 FROM value vs WHERE vs.resource_id=r.id AND vs.property_id IN ($searchIds) AND COALESCE(vs.value, vs.uri, '') LIKE :search_value ESCAPE '\\\\'))";
            $params['search_id'] = ctype_digit($search) ? (int) $search : 0;
            $params['search_value'] = '%' . $this->escapeLikeValue($search) . '%';
            $types['search_id'] = ParameterType::INTEGER;
        }

        $changedOnly = $this->queryString($query, 'changed_only', 1);
        if ($changedOnly !== '') {
            if ($changedOnly !== '1') {
                throw new \InvalidArgumentException('Invalid changed filter.');
            }
            $rawIds = $this->queryString($query, 'changed_ids', self::FILTER_IDS_MAX_CHARS);
            $parts = explode(',', $rawIds);
            if (
                count($parts) > self::LOADER_MAX_IDS
                || array_filter($parts, static fn ($id) => !ctype_digit($id) || (int) $id < 1 || (int) $id > 2147483647)
            ) {
                throw new \InvalidArgumentException('Invalid changed rows.');
            }
            $changedIds = array_values(array_unique(array_map('intval', $parts)));
            if (!$changedIds || in_array(0, $changedIds, true)) {
                throw new \InvalidArgumentException('Invalid changed rows.');
            }
            $placeholders = [];
            foreach ($changedIds as $index => $id) {
                $key = 'changed_id_' . $index;
                $placeholders[] = ':' . $key;
                $params[$key] = $id;
                $types[$key] = ParameterType::INTEGER;
            }
            $where[] = 'r.id IN (' . implode(', ', $placeholders) . ')';
        }

        $quality = $this->queryString($query, 'quality', 40);
        $qualityConditions = $this->qualityConditions();
        if ($quality !== '' && $quality !== 'all') {
            if (!isset($qualityConditions[$quality])) {
                throw new \InvalidArgumentException('Invalid quality filter.');
            }
            $where[] = $this->pageQualityCondition($quality);
        }

        $publisherId = $this->propertyId('publisher');
        $isFreeId = $this->propertyId('is_free');
        $expressions = $this->itemExpressions($publisherId, $isFreeId);
        $propertyFilters = [
            'category' => ['ids' => [$this->propertyId('category')], 'type' => $this->customVocabularyType('category')],
            'provider' => ['ids' => [$this->propertyId('provider')], 'type' => 'literal'],
            'level' => ['ids' => [$this->propertyId('level')], 'type' => $this->customVocabularyType('level')],
            'credential' => ['ids' => [$this->propertyId('credential')], 'type' => $this->customVocabularyType('credential')],
            'language' => ['ids' => [$this->propertyId('language')], 'type' => 'literal'],
            'keywords' => ['ids' => [$this->propertyId('keywords')], 'type' => 'literal'],
            'source_url' => ['ids' => [$this->propertyId('source_url')], 'type' => null],
            'slug' => ['ids' => [$this->propertyId('slug')], 'type' => null],
            'duration' => ['ids' => [$this->propertyId('duration')], 'type' => 'literal'],
            'publisher' => ['ids' => [$publisherId], 'type' => null],
            'is_free' => ['ids' => [$isFreeId], 'type' => 'literal'],
        ];
        $customFilter = $this->customFilterCondition($query, $expressions, $propertyFilters, $params, $types);
        if ($customFilter !== null) {
            $where[] = $customFilter;
        }

        $sorts = [
            'id' => 'r.id',
            'is_public' => 'r.is_public',
            'modified' => 'r.modified',
            'created' => 'r.created',
            'title' => $expressions['title'],
            'description_length' => $expressions['description_length'],
            'keywords_count' => $expressions['keywords_count'],
        ];
        $sort = $this->queryString($query, 'sort', 30) ?: 'id';
        $direction = strtolower($this->queryString($query, 'direction', 4) ?: 'desc');
        if (!isset($sorts[$sort]) || !in_array($direction, ['asc', 'desc'], true)) {
            throw new \InvalidArgumentException('Invalid order.');
        }
        return [
            'empty_cart' => false,
            'where_sql' => implode(' AND ', $where),
            'params' => $params,
            'types' => $types,
            'sort_sql' => $sorts[$sort] . ' ' . strtoupper($direction),
            'expressions' => $expressions,
        ];
    }

    private function fetchResourceRows(array $plan, int $limit, int $offset): array
    {
        $ids = $this->connection->executeQuery(
            'SELECT r.id FROM resource r WHERE ' . $plan['where_sql']
            . ' ORDER BY ' . $plan['sort_sql']
            . ' LIMIT ' . $limit . ' OFFSET ' . $offset,
            $plan['params'],
            $plan['types']
        )->fetchFirstColumn();
        if (!$ids) {
            return [];
        }
        $expressions = $plan['expressions'];
        $params = ['item_type' => 'Omeka\\Entity\\Item'];
        $types = ['item_type' => ParameterType::STRING];
        $placeholders = [];
        foreach (array_values($ids) as $index => $id) {
            $key = 'page_id_' . $index;
            $placeholders[] = ':' . $key;
            $params[$key] = (int) $id;
            $types[$key] = ParameterType::INTEGER;
        }
        $rows = $this->connection->executeQuery(
            'SELECT r.id, r.is_public, r.created, r.modified, r.thumbnail_id, r.owner_id, u.name AS editor, '
            . $expressions['title'] . ' AS effective_title, '
            . $expressions['description'] . ' AS effective_description, '
            . $expressions['description_length'] . ' AS description_length, '
            . $expressions['keywords_count'] . ' AS keywords_count, '
            . $expressions['publisher'] . ' AS publisher, '
            . $expressions['is_free'] . ' AS is_free'
            . ' FROM resource r LEFT JOIN `user` u ON u.id = r.owner_id'
            . ' WHERE r.resource_type=:item_type AND r.resource_class_id=:resource_class_id'
            . ' AND r.id IN (' . implode(', ', $placeholders) . ')',
            $params + ['resource_class_id' => $this->resourceClassId()],
            $types
        )->fetchAllAssociative();
        $rowsById = [];
        foreach ($rows as $row) {
            $rowsById[(int) $row['id']] = $row;
        }
        return array_values(array_filter(
            array_map(static fn ($id) => $rowsById[(int) $id] ?? null, $ids),
            static fn ($row) => $row !== null
        ));
    }

    private function itemExpressions(int $publisherId, int $isFreeId): array
    {
        $title = $this->valueExpression([$this->propertyId('title'), $this->propertyId('title_dc')]);
        $description = $this->valueExpression([$this->propertyId('description'), $this->propertyId('description_dc')]);
        return [
            'title' => $title,
            'description' => $description,
            'description_length' => 'CHAR_LENGTH(' . $description . ')',
            'keywords_count' => '(SELECT COUNT(*) FROM value vkw WHERE vkw.resource_id=r.id AND vkw.property_id='
                . $this->propertyId('keywords') . " AND vkw.type='literal' AND TRIM(COALESCE(vkw.value, ''))<>'')",
            'publisher' => $this->valueExpression([$publisherId]),
            'is_free' => $this->valueExpression([$isFreeId]),
        ];
    }

    private function valueExpression(array $propertyIds): string
    {
        $values = [];
        foreach ($propertyIds as $propertyId) {
            $propertyId = (int) $propertyId;
            $values[] = "NULLIF((SELECT COALESCE(vx.value, vx.uri, '') FROM value vx WHERE vx.resource_id=r.id AND vx.property_id=$propertyId ORDER BY vx.id LIMIT 1), '')";
        }
        return 'COALESCE(' . implode(', ', $values) . ", '')";
    }

    private function customFilterCondition(
        array $query,
        array $expressions,
        array $propertyFilters,
        array &$params,
        array &$types
    ): ?string {
        $raw = $this->queryString($query, 'filters_json', 12000);
        $logic = strtoupper($this->queryString($query, 'filters_logic', 3) ?: 'AND');
        if (!in_array($logic, ['AND', 'OR'], true)) {
            throw new \InvalidArgumentException('Invalid custom filter logic.');
        }
        if ($raw === '') {
            return null;
        }
        try {
            $rules = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \InvalidArgumentException('Invalid custom filters.');
        }
        if (!is_array($rules) || !array_is_list($rules) || count($rules) > 25) {
            throw new \InvalidArgumentException('Invalid custom filters.');
        }

        $controlledFields = ['category', 'provider', 'level', 'credential', 'language', 'visibility', 'has_thumbnail', 'is_free'];
        $textFields = ['title', 'description', 'keywords', 'source_url', 'slug', 'duration', 'publisher'];
        $numericFields = ['id', 'description_length'];
        $dateFields = ['created', 'modified'];
        $textOperators = ['contains', 'not_contains', 'eq', 'neq', 'starts_with', 'ends_with', 'is_empty', 'is_not_empty'];
        $controlledOperators = ['eq', 'neq', 'is_empty', 'is_not_empty'];
        $comparisonOperators = ['eq', 'neq', 'lt', 'lte', 'gt', 'gte'];
        $sqlOperators = ['eq' => '=', 'neq' => '<>', 'lt' => '<', 'lte' => '<=', 'gt' => '>', 'gte' => '>='];
        $conditions = [];
        foreach ($rules as $index => $rule) {
            if (
                !is_array($rule)
                || array_diff(array_keys($rule), ['field', 'operator', 'value'])
                || !is_string($rule['field'] ?? null)
                || !is_string($rule['operator'] ?? null)
                || !is_string($rule['value'] ?? '')
            ) {
                throw new \InvalidArgumentException('Invalid custom filter rule.');
            }
            $field = $rule['field'];
            $operator = $rule['operator'];
            $value = $rule['value'] ?? '';
            if (mb_strlen($value) > 240 || !mb_check_encoding($value, 'UTF-8')) {
                throw new \InvalidArgumentException('Invalid custom filter value.');
            }
            $allowedOperators = in_array($field, $controlledFields, true)
                ? $controlledOperators
                : (in_array($field, $textFields, true)
                    ? $textOperators
                    : ((in_array($field, $numericFields, true) || in_array($field, $dateFields, true))
                        ? $comparisonOperators : []));
            if (!in_array($operator, $allowedOperators, true)) {
                throw new \InvalidArgumentException('Unsupported custom filter.');
            }
            $key = 'cf_' . $index;
            $isEmptyOperator = in_array($operator, ['is_empty', 'is_not_empty'], true);
            if (!$isEmptyOperator && $value === '') {
                throw new \InvalidArgumentException('Custom filter value is required.');
            }
            if ($field === 'language' && !$isEmptyOperator) {
                if (!preg_match('/\A[a-z]{2,3}\z/i', $value)) {
                    throw new \InvalidArgumentException('Invalid language filter.');
                }
                $value = strtolower($value);
            }

            if (in_array($field, $numericFields, true)) {
                if (!ctype_digit($value) || ($field === 'id' && (int) $value < 1)) {
                    throw new \InvalidArgumentException('Invalid numeric filter value.');
                }
                $params[$key] = (int) $value;
                $types[$key] = ParameterType::INTEGER;
                $expression = $field === 'id' ? 'r.id' : $expressions['description_length'];
                $conditions[] = $expression . ' ' . $sqlOperators[$operator] . ' :' . $key;
                continue;
            }
            if (in_array($field, $dateFields, true)) {
                $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
                if (!$date || $date->format('Y-m-d') !== $value) {
                    throw new \InvalidArgumentException('Invalid date filter value.');
                }
                $params[$key] = $value;
                $types[$key] = ParameterType::STRING;
                $conditions[] = 'DATE(r.' . $field . ') ' . $sqlOperators[$operator] . ' :' . $key;
                continue;
            }

            if ($field === 'visibility') {
                $expression = "CASE WHEN r.is_public=1 THEN 'public' ELSE 'private' END";
                if ($isEmptyOperator) {
                    $conditions[] = $operator === 'is_empty' ? 'r.is_public IS NULL' : 'r.is_public IS NOT NULL';
                } else {
                    if (!in_array($value, ['public', 'private'], true)) {
                        throw new \InvalidArgumentException('Invalid visibility option.');
                    }
                    $params[$key] = $value;
                    $types[$key] = ParameterType::STRING;
                    $conditions[] = $expression . ' ' . $sqlOperators[$operator] . ' :' . $key;
                }
                continue;
            }
            if ($field === 'has_thumbnail') {
                if ($isEmptyOperator) {
                    $conditions[] = $operator === 'is_empty'
                        ? 'r.thumbnail_id IS NULL' : 'r.thumbnail_id IS NOT NULL';
                } else {
                    if (!in_array($value, ['0', '1'], true)) {
                        throw new \InvalidArgumentException('Invalid thumbnail option.');
                    }
                    $params[$key] = (int) $value;
                    $types[$key] = ParameterType::INTEGER;
                    $conditions[] = '(CASE WHEN r.thumbnail_id IS NULL THEN 0 ELSE 1 END) '
                        . $sqlOperators[$operator] . ' :' . $key;
                }
                continue;
            }

            if (isset($propertyFilters[$field])) {
                $filter = $propertyFilters[$field];
                $propertyIds = implode(',', array_map('intval', $filter['ids']));
                $propertyWhere = 'vf.resource_id=r.id AND vf.property_id IN (' . $propertyIds . ')';
                if ($filter['type'] !== null) {
                    $propertyWhere .= " AND vf.type='" . $filter['type'] . "'";
                }
                $propertyValue = "COALESCE(vf.value, vf.uri, '')";
                if ($field === 'language') {
                    $propertyValue = 'LOWER(' . $propertyValue . ')';
                }
                if ($isEmptyOperator) {
                    $hasValue = "EXISTS (SELECT 1 FROM value vf WHERE $propertyWhere AND TRIM($propertyValue)<>'')";
                    $conditions[] = $operator === 'is_empty' ? 'NOT ' . $hasValue : $hasValue;
                    continue;
                }
                $match = $operator;
                if (in_array($operator, ['contains', 'not_contains', 'starts_with', 'ends_with'], true)) {
                    $escaped = $this->escapeLikeValue($value);
                    $pattern = match ($operator) {
                        'contains', 'not_contains' => '%' . $escaped . '%',
                        'starts_with' => $escaped . '%',
                        'ends_with' => '%' . $escaped,
                    };
                    $params[$key] = $pattern;
                    $types[$key] = ParameterType::STRING;
                    $match = in_array($operator, ['not_contains'], true) ? 'not_like' : 'like';
                } else {
                    $params[$key] = $value;
                    $types[$key] = ParameterType::STRING;
                }
                $comparison = match ($match) {
                    'eq' => "$propertyValue = :$key",
                    'neq' => "$propertyValue = :$key",
                    'like' => "$propertyValue LIKE :$key ESCAPE '\\\\'",
                    'not_like' => "$propertyValue LIKE :$key ESCAPE '\\\\'",
                    default => throw new \InvalidArgumentException('Unsupported text filter.'),
                };
                $exists = "EXISTS (SELECT 1 FROM value vf WHERE $propertyWhere AND $comparison)";
                $conditions[] = in_array($operator, ['neq', 'not_contains'], true) ? 'NOT ' . $exists : $exists;
                continue;
            }

            $expression = match ($field) {
                'title' => $expressions['title'],
                'description' => $expressions['description'],
                default => throw new \InvalidArgumentException('Unsupported custom filter field.'),
            };
            if ($isEmptyOperator) {
                $conditions[] = $operator === 'is_empty' ? "$expression = ''" : "$expression <> ''";
                continue;
            }
            if (in_array($operator, ['contains', 'not_contains', 'starts_with', 'ends_with'], true)) {
                $escaped = $this->escapeLikeValue($value);
                $pattern = match ($operator) {
                    'contains', 'not_contains' => '%' . $escaped . '%',
                    'starts_with' => $escaped . '%',
                    'ends_with' => '%' . $escaped,
                };
                $params[$key] = $pattern;
                $types[$key] = ParameterType::STRING;
                $comparison = "$expression LIKE :$key ESCAPE '\\\\'";
                $conditions[] = $operator === 'not_contains' ? 'NOT (' . $comparison . ')' : $comparison;
            } else {
                $params[$key] = $value;
                $types[$key] = ParameterType::STRING;
                $conditions[] = $expression . ' ' . $sqlOperators[$operator] . ' :' . $key;
            }
        }
        return $conditions ? '(' . implode(' ' . $logic . ' ', $conditions) . ')' : null;
    }

    private function escapeLikeValue(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    private function resolveRequiredMappings(): void
    {
        $this->resolvePropertyIds();
        $this->resolveCustomVocabularies();
        $this->resourceClassId();
    }

    private function resolvePropertyIds(): void
    {
        if (count($this->schemaPropertyIds) === count(self::PROPERTY_TERMS)) {
            return;
        }

        $terms = array_values(self::PROPERTY_TERMS);
        $termToKey = array_flip(self::PROPERTY_TERMS);
        if (count($termToKey) !== count(self::PROPERTY_TERMS)) {
            throw new \LogicException('DexGrid property terms must be unique.');
        }
        $placeholders = [];
        $params = [];
        foreach ($terms as $index => $term) {
            $key = 'rdf_term_' . $index;
            $placeholders[] = ':' . $key;
            $params[$key] = $term;
        }
        $rows = $this->connection->executeQuery(
            'SELECT p.id, CONCAT(v.prefix, \':\', p.local_name) AS term '
            . 'FROM property p INNER JOIN vocabulary v ON v.id=p.vocabulary_id '
            . 'WHERE CONCAT(v.prefix, \':\', p.local_name) IN (' . implode(', ', $placeholders) . ')',
            $params
        )->fetchAllAssociative();
        $resolved = [];
        $ids = [];
        foreach ($rows as $row) {
            $key = $termToKey[$row['term'] ?? ''] ?? null;
            $id = $row['id'] ?? null;
            if (
                $key === null
                || isset($resolved[$key])
                || !ctype_digit((string) $id)
                || (int) $id < 1
                || isset($ids[(int) $id])
            ) {
                throw new \RuntimeException('Required RDF property mapping is ambiguous.');
            }
            $resolved[$key] = (int) $id;
            $ids[(int) $id] = true;
        }
        if (count($resolved) !== count(self::PROPERTY_TERMS)) {
            throw new \RuntimeException('Required RDF properties are unavailable.');
        }
        $this->schemaPropertyIds = $resolved;
    }

    private function propertyId(string $key): int
    {
        if (!array_key_exists($key, self::PROPERTY_TERMS)) {
            throw new \LogicException('Unknown DexGrid property key.');
        }
        $this->resolvePropertyIds();
        return $this->schemaPropertyIds[$key];
    }

    private function resolveCustomVocabularies(): void
    {
        if (count($this->customVocabularies) === count(self::CUSTOM_VOCABULARY_LABELS)) {
            return;
        }
        $labels = array_values(self::CUSTOM_VOCABULARY_LABELS);
        $labelToKey = array_flip(self::CUSTOM_VOCABULARY_LABELS);
        $placeholders = [];
        $params = [];
        foreach ($labels as $index => $label) {
            $key = 'vocabulary_label_' . $index;
            $placeholders[] = ':' . $key;
            $params[$key] = $label;
        }
        $rows = $this->connection->executeQuery(
            'SELECT id, label, terms FROM custom_vocab WHERE label IN (' . implode(', ', $placeholders) . ')',
            $params
        )->fetchAllAssociative();
        $resolved = [];
        $ids = [];
        foreach ($rows as $row) {
            $key = $labelToKey[$row['label'] ?? ''] ?? null;
            $id = $row['id'] ?? null;
            if (
                $key === null
                || isset($resolved[$key])
                || !ctype_digit((string) $id)
                || (int) $id < 1
                || isset($ids[(int) $id])
            ) {
                throw new \RuntimeException('Required custom vocabulary mapping is ambiguous.');
            }
            $resolved[$key] = $row;
            $ids[(int) $id] = true;
        }
        if (count($resolved) !== count(self::CUSTOM_VOCABULARY_LABELS)) {
            throw new \RuntimeException('Required custom vocabularies are unavailable.');
        }
        $this->customVocabularies = $resolved;
    }

    private function customVocabularyId(string $key): int
    {
        if (!array_key_exists($key, self::CUSTOM_VOCABULARY_LABELS)) {
            throw new \LogicException('Unknown DexGrid vocabulary key.');
        }
        $this->resolveCustomVocabularies();
        return (int) $this->customVocabularies[$key]['id'];
    }

    private function customVocabularyType(string $key): string
    {
        return 'customvocab:' . $this->customVocabularyId($key);
    }

    private function resourceClassId(): int
    {
        if ($this->resolvedResourceClassId !== null) {
            return $this->resolvedResourceClassId;
        }
        return $this->resolvedResourceClassId = $this->resolveResourceClassId(self::RESOURCE_CLASS_TERM);
    }

    private function itemListClassId(): int
    {
        if ($this->resolvedItemListClassId !== null) {
            return $this->resolvedItemListClassId;
        }
        return $this->resolvedItemListClassId = $this->resolveResourceClassId(self::ITEM_LIST_RESOURCE_CLASS_TERM);
    }

    private function resolveResourceClassId(string $term): int
    {
        $ids = $this->connection->executeQuery(
            'SELECT rc.id FROM resource_class rc '
            . 'INNER JOIN vocabulary v ON v.id=rc.vocabulary_id '
            . 'WHERE CONCAT(v.prefix, \':\', rc.local_name)=:term',
            ['term' => $term]
        )->fetchFirstColumn();
        if (count($ids) !== 1 || !ctype_digit((string) $ids[0]) || (int) $ids[0] < 1) {
            throw new \RuntimeException('Required resource class is unavailable.');
        }
        return (int) $ids[0];
    }

    private function requestedExportColumns(array $query): array
    {
        $scope = $this->queryString($query, 'column_scope', 10) ?: 'visible';
        if ($scope === 'all') {
            return self::EXPORT_COLUMNS;
        }
        if ($scope === 'loader') {
            return [
                'id' => self::EXPORT_COLUMNS['id'],
                'title' => self::EXPORT_COLUMNS['title'],
                'source_url' => self::EXPORT_COLUMNS['source_url'],
                'description' => self::EXPORT_COLUMNS['description'],
            ];
        }
        if ($scope !== 'visible') {
            throw new \InvalidArgumentException('Invalid export column scope.');
        }
        $raw = $this->queryString($query, 'columns_json', 2000);
        $selected = [];
        if ($raw !== '') {
            try {
                $selected = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                throw new \InvalidArgumentException('Invalid export columns.');
            }
            if (!is_array($selected) || !array_is_list($selected) || count($selected) > count(self::EXPORT_COLUMNS)) {
                throw new \InvalidArgumentException('Invalid export columns.');
            }
        }
        foreach ($selected as $field) {
            if (!is_string($field) || !array_key_exists($field, self::EXPORT_COLUMNS)) {
                throw new \InvalidArgumentException('Invalid export column.');
            }
        }
        $selected = array_fill_keys($selected, true);
        $columns = ['id' => self::EXPORT_COLUMNS['id'], 'title' => self::EXPORT_COLUMNS['title']];
        foreach (self::EXPORT_COLUMNS as $field => $label) {
            if (!in_array($field, ['id', 'title'], true) && isset($selected[$field])) {
                $columns[$field] = $label;
            }
        }
        return $columns;
    }

    private function createExportResponse(array $query, string $format, array $columns): StreamResponse
    {
        $temporaryFile = null;
        $sheetFile = null;
        $stream = null;
        $writer = null;
        $zip = null;
        try {
            if ($format === 'xlsx') {
                $this->ensurePrivateDirectory($this->tempDir);
                $temporaryFile = tempnam($this->tempDir, 'dexgrid-report-');
                $sheetFile = tempnam($this->tempDir, 'dexgrid-sheet-');
                if ($temporaryFile === false || $sheetFile === false) {
                    throw new \RuntimeException('Private export temporary storage is unavailable.');
                }
                if (!chmod($temporaryFile, 0600) || !chmod($sheetFile, 0600)) {
                    throw new \RuntimeException('Export temporary file permissions could not be set.');
                }
                $zip = new \ZipArchive();
                if ($zip->open($temporaryFile, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                    throw new \RuntimeException('XLSX archive could not be created.');
                }
                $writer = new \XMLWriter();
                if (!$writer->openUri($sheetFile)) {
                    throw new \RuntimeException('XLSX worksheet could not be created.');
                }
                $this->startWorksheet($writer, $columns);
            } else {
                $stream = fopen('php://temp/maxmemory:8388608', 'w+b');
                if ($stream === false) {
                    throw new \RuntimeException('CSV stream could not be created.');
                }
                if (fwrite($stream, "\xEF\xBB\xBF") !== 3 || !$this->writeCsvRow($stream, array_values($columns))) {
                    throw new \RuntimeException('CSV header could not be written.');
                }
            }

            if ($this->connection->getTransactionNestingLevel() !== 0) {
                throw new \RuntimeException('Export cannot start inside another transaction.');
            }
            $this->connection->executeStatement('SET TRANSACTION READ ONLY');
            $this->connection->beginTransaction();
            try {
                $plan = $this->buildQueryPlan($query);
                $total = $plan['empty_cart']
                    ? 0
                    : (int) $this->connection->executeQuery(
                        'SELECT COUNT(*) FROM resource r WHERE ' . $plan['where_sql'],
                        $plan['params'],
                        $plan['types']
                    )->fetchOne();
                $rowNumber = 2;
                if (!$plan['empty_cart']) {
                    for ($offset = 0; $offset < $total; $offset += 500) {
                        $resourceRows = $this->fetchResourceRows($plan, 500, $offset);
                        foreach ($this->hydrateItems($resourceRows) as $item) {
                            $row = $this->exportRow($item, array_keys($columns));
                            if ($format === 'xlsx') {
                                $this->writeWorksheetRow($writer, $row, $rowNumber++, array_keys($columns));
                            } elseif (!$this->writeCsvRow($stream, $row, array_keys($columns))) {
                                throw new \RuntimeException('CSV row could not be written.');
                            }
                        }
                    }
                }
                if ($format === 'xlsx') {
                    $this->finishWorksheet($writer, count($columns), $rowNumber - 1);
                    $writer = null;
                    $this->addXlsxParts($zip, $sheetFile);
                    if (!$zip->close()) {
                        throw new \RuntimeException('XLSX archive could not be finalized.');
                    }
                    $zip = null;
                }
                $this->connection->commit();
            } catch (\Throwable $exception) {
                if ($this->connection->getTransactionNestingLevel() > 0) {
                    $this->connection->rollBack();
                }
                throw $exception;
            }

            if ($format === 'csv') {
                if (!rewind($stream)) {
                    throw new \RuntimeException('CSV stream could not be rewound.');
                }
            } else {
                $stream = fopen($temporaryFile, 'rb');
                if ($stream === false) {
                    throw new \RuntimeException('XLSX archive could not be opened for download.');
                }
            }
            $response = new StreamResponse();
            $response->setStream($stream);
            $response->setContentLength($format === 'csv' ? fstat($stream)['size'] : filesize($temporaryFile));
            if ($format === 'xlsx') {
                $response->setStreamName($temporaryFile);
                $response->setCleanup(true);
                $temporaryFile = null;
            }
            $headers = $response->getHeaders();
            $headers->addHeaderLine(
                'Content-Type',
                $format === 'xlsx'
                    ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
                    : 'text/csv; charset=UTF-8'
            );
            $headers->addHeaderLine(
                'Content-Disposition',
                sprintf('attachment; filename="dexgrid-reporte-%s.%s"', date('Ymd-Hi'), $format)
            );
            $headers->addHeaderLine('Cache-Control', 'no-store');
            $headers->addHeaderLine('Pragma', 'no-cache');
            $stream = null;
            return $response;
        } finally {
            if ($writer instanceof \XMLWriter) {
                $writer->flush();
                $writer = null;
            }
            if ($zip instanceof \ZipArchive) {
                $zip->close();
            }
            if (is_resource($stream)) {
                fclose($stream);
            }
            foreach ([$sheetFile, $temporaryFile] as $path) {
                if (is_string($path) && is_file($path) && !unlink($path)) {
                    error_log('DexGrid export temporary file cleanup failed.');
                }
            }
        }
    }

    private function exportRow(array $item, array $fields): array
    {
        $values = [];
        foreach ($fields as $field) {
            $value = match ($field) {
                'id' => (int) $item['id'],
                'title' => $item['title'],
                'is_public' => $item['is_public'] ? 'Público' : 'Privado',
                'keywords' => implode('; ', $item['keywords']),
                'keywords_count' => (int) $item['keywords_count'],
                'description_length' => (int) $item['description_length'],
                'has_thumbnail' => $item['has_thumbnail'],
                'is_free' => $item['is_free'],
                'links' => implode(' | ', array_filter([
                    '/admin/item/' . $item['id'],
                    $item['slug'] !== '' ? '/curso/' . rawurlencode($item['slug']) : '',
                    $item['source_url'],
                ])),
                default => $item[$field] ?? '',
            };
            $values[] = $value;
        }
        return $values;
    }

    private function writeCsvRow($stream, array $values, ?array $fields = null): bool
    {
        if ($fields !== null) {
            foreach ($values as $index => $value) {
                $numeric = in_array($fields[$index] ?? '', ['id', 'keywords_count', 'description_length'], true);
                if (!$numeric && preg_match('/\A[=+@]/u', (string) $value)) {
                    $values[$index] = "'" . $value;
                }
            }
        }
        return fputcsv($stream, $values, ',', '"', '') !== false;
    }

    private function startWorksheet(\XMLWriter $writer, array $columns): void
    {
        $writer->startDocument('1.0', 'UTF-8', 'yes');
        $writer->startElement('worksheet');
        $writer->writeAttribute('xmlns', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $writer->writeAttribute('xmlns:r', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');
        $writer->startElement('sheetViews');
        $writer->startElement('sheetView');
        $writer->writeAttribute('workbookViewId', '0');
        $writer->startElement('pane');
        $writer->writeAttribute('ySplit', '1');
        $writer->writeAttribute('topLeftCell', 'A2');
        $writer->writeAttribute('activePane', 'bottomLeft');
        $writer->writeAttribute('state', 'frozen');
        $writer->endElement();
        $writer->startElement('selection');
        $writer->writeAttribute('pane', 'bottomLeft');
        $writer->writeAttribute('activeCell', 'A2');
        $writer->writeAttribute('sqref', 'A2');
        $writer->endElement();
        $writer->endElement();
        $writer->endElement();
        $writer->startElement('sheetFormatPr');
        $writer->writeAttribute('defaultRowHeight', '15');
        $writer->endElement();
        $writer->startElement('cols');
        foreach (array_keys($columns) as $index => $field) {
            $writer->startElement('col');
            $writer->writeAttribute('min', (string) ($index + 1));
            $writer->writeAttribute('max', (string) ($index + 1));
            $writer->writeAttribute('width', (string) $this->xlsxColumnWidth($field));
            $writer->writeAttribute('customWidth', '1');
            $writer->endElement();
        }
        $writer->endElement();
        $writer->startElement('sheetData');
        $this->writeWorksheetRow($writer, array_values($columns), 1, array_keys($columns), true);
    }

    private function writeWorksheetRow(\XMLWriter $writer, array $values, int $rowNumber, array $fields, bool $header = false): void
    {
        $writer->startElement('row');
        $writer->writeAttribute('r', (string) $rowNumber);
        if ($header) {
            $writer->writeAttribute('ht', '22');
            $writer->writeAttribute('customHeight', '1');
        }
        foreach ($values as $index => $value) {
            $field = $fields[$index];
            $writer->startElement('c');
            $writer->writeAttribute('r', $this->excelColumnName($index + 1) . $rowNumber);
            if ($header) {
                $writer->writeAttribute('s', '1');
            }
            if (!$header && in_array($field, ['id', 'keywords_count', 'description_length'], true)) {
                $writer->startElement('v');
                $writer->text((string) (int) $value);
                $writer->endElement();
            } else {
                $writer->writeAttribute('t', 'inlineStr');
                $writer->startElement('is');
                $writer->startElement('t');
                $writer->writeAttribute('xml:space', 'preserve');
                $writer->text($this->cleanXmlText((string) $value));
                $writer->endElement();
                $writer->endElement();
            }
            $writer->endElement();
        }
        $writer->endElement();
    }

    private function finishWorksheet(\XMLWriter $writer, int $columnCount, int $lastRow): void
    {
        $writer->endElement();
        $writer->startElement('autoFilter');
        $writer->writeAttribute(
            'ref',
            'A1:' . $this->excelColumnName($columnCount) . max(1, $lastRow)
        );
        $writer->endElement();
        $writer->endElement();
        $writer->endDocument();
        if ($writer->flush() === false) {
            throw new \RuntimeException('XLSX worksheet could not be flushed.');
        }
    }

    private function addXlsxParts(\ZipArchive $zip, string $sheetFile): void
    {
        $parts = [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                . '<Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
                . '</Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
                . '</Relationships>',
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                . '<sheets><sheet name="Reporte" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
                . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
                . '</Relationships>',
            'xl/styles.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
                . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
                . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
                . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
                . '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
                . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" applyFont="1" xfId="0"/></cellXfs>'
                . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>',
        ];
        foreach ($parts as $name => $contents) {
            if (!$zip->addFromString($name, $contents)) {
                throw new \RuntimeException('XLSX package part could not be written.');
            }
        }
        if (!$zip->addFile($sheetFile, 'xl/worksheets/sheet1.xml')) {
            throw new \RuntimeException('XLSX worksheet could not be added.');
        }
    }

    private function cleanXmlText(string $value): string
    {
        if (!mb_check_encoding($value, 'UTF-8')) {
            throw new \RuntimeException('Export contains invalid UTF-8.');
        }
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $value);
        if (!is_string($cleaned)) {
            throw new \RuntimeException('Export text could not be sanitized.');
        }
        return $cleaned;
    }

    private function excelColumnName(int $number): string
    {
        $name = '';
        while ($number > 0) {
            $remainder = ($number - 1) % 26;
            $name = chr(65 + $remainder) . $name;
            $number = intdiv($number - 1, 26);
        }
        return $name;
    }

    private function xlsxColumnWidth(string $field): int
    {
        return match ($field) {
            'id' => 10,
            'title' => 42,
            'category', 'provider', 'credential', 'publisher' => 34,
            'keywords', 'description' => 60,
            'source_url', 'links' => 48,
            'created', 'modified' => 22,
            default => 20,
        };
    }

    private function qualityConditions(): array
    {
        return [
            'private' => 'r.is_public = 0',
            'private_draft' => \DexGrid\Service\LifecyclePolicy::privateDraftCondition(),
            'private_retired' => \DexGrid\Service\LifecyclePolicy::privateRetiredCondition(),
            'uncategorized' => 'COALESCE(q.has_category, 0) = 0',
            'no_description' => 'COALESCE(q.has_description, 0) = 0',
            'placeholder_null' => $this->placeholderNullCondition(),
            'short_description' => '(COALESCE(q.short_schema_description, 0) = 1 OR '
                . '(COALESCE(q.has_schema_description, 0) = 0 AND COALESCE(q.short_dc_description, 0) = 1))',
            'no_level' => 'COALESCE(q.has_level, 0) = 0',
            'no_keywords' => 'COALESCE(q.has_keywords, 0) = 0',
            'no_duration' => 'COALESCE(q.has_duration, 0) = 0',
        ];
    }

    private function qualityJoin(): string
    {
        return 'LEFT JOIN (SELECT resource_id, '
            . 'MAX(CASE WHEN property_id=' . $this->propertyId('category') . " AND type='" . $this->customVocabularyType('category') . "' AND value<>'' THEN 1 ELSE 0 END) AS has_category, "
            . 'MAX(CASE WHEN property_id IN (' . $this->propertyId('description') . ', ' . $this->propertyId('description_dc') . ") AND type='literal' AND value<>'' THEN 1 ELSE 0 END) AS has_description, "
            . 'MAX(CASE WHEN property_id=' . $this->propertyId('description') . " AND type='literal' AND value<>'' THEN 1 ELSE 0 END) AS has_schema_description, "
            . 'MAX(CASE WHEN property_id=' . $this->propertyId('description') . " AND type='literal' AND CHAR_LENGTH(value)<60 THEN 1 ELSE 0 END) AS short_schema_description, "
            . 'MAX(CASE WHEN property_id=' . $this->propertyId('description_dc') . " AND type='literal' AND CHAR_LENGTH(value)<60 THEN 1 ELSE 0 END) AS short_dc_description, "
            . 'MAX(CASE WHEN property_id=' . $this->propertyId('level') . " AND type='" . $this->customVocabularyType('level') . "' AND value<>'' THEN 1 ELSE 0 END) AS has_level, "
            . 'MAX(CASE WHEN property_id=' . $this->propertyId('keywords') . " AND type='literal' AND value<>'' THEN 1 ELSE 0 END) AS has_keywords, "
            . 'MAX(CASE WHEN property_id=' . $this->propertyId('duration') . " AND type='literal' AND value<>'' THEN 1 ELSE 0 END) AS has_duration "
            . 'FROM value WHERE property_id IN ('
            . implode(',', [
                $this->propertyId('category'),
                $this->propertyId('description'),
                $this->propertyId('description_dc'),
                $this->propertyId('level'),
                $this->propertyId('keywords'),
                $this->propertyId('duration'),
            ])
            . ') GROUP BY resource_id) q ON q.resource_id=r.id';
    }

    private function pageQualityCondition(string $quality): string
    {
        $exists = static fn (int $property, string $type) =>
            "EXISTS (SELECT 1 FROM value qv WHERE qv.resource_id=r.id AND qv.property_id=$property AND qv.type='$type' AND qv.value<>'')";
        return match ($quality) {
            'private' => 'r.is_public = 0',
            'private_draft' => \DexGrid\Service\LifecyclePolicy::privateDraftCondition(),
            'private_retired' => \DexGrid\Service\LifecyclePolicy::privateRetiredCondition(),
            'uncategorized' => 'NOT ' . $exists($this->propertyId('category'), $this->customVocabularyType('category')),
            'no_description' => '(NOT ' . $exists($this->propertyId('description'), 'literal')
                . ' AND NOT ' . $exists($this->propertyId('description_dc'), 'literal') . ')',
            'placeholder_null' => $this->placeholderNullCondition(),
            'short_description' => '(EXISTS (SELECT 1 FROM value qv WHERE qv.resource_id=r.id AND qv.property_id='
                . $this->propertyId('description') . " AND qv.type='literal' AND CHAR_LENGTH(qv.value)<60)"
                . ' OR (NOT ' . $exists($this->propertyId('description'), 'literal')
                . ' AND EXISTS (SELECT 1 FROM value qv WHERE qv.resource_id=r.id AND qv.property_id='
                . $this->propertyId('description_dc') . " AND qv.type='literal' AND CHAR_LENGTH(qv.value)<60)))",
            'no_level' => 'NOT ' . $exists($this->propertyId('level'), $this->customVocabularyType('level')),
            'no_keywords' => 'NOT ' . $exists($this->propertyId('keywords'), 'literal'),
            'no_duration' => 'NOT ' . $exists($this->propertyId('duration'), 'literal'),
            default => throw new \InvalidArgumentException('Invalid quality filter.'),
        };
    }

    private function placeholderNullCondition(): string
    {
        $propertyIds = implode(',', [
            $this->propertyId('title'),
            $this->propertyId('title_dc'),
            $this->propertyId('description'),
            $this->propertyId('description_dc'),
            $this->propertyId('keywords'),
        ]);
        return "EXISTS (SELECT 1 FROM value qv WHERE qv.resource_id=r.id "
            . "AND qv.property_id IN ($propertyIds) AND qv.type='literal' "
            . "AND TRIM(COALESCE(qv.value, '')) IN ('NULL', 'null', 'N/A', 'n/a', 'None'))";
    }

    private function ensurePrivateDirectory(string $directory): void
    {
        if (is_link($directory) || (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory))) {
            throw new \RuntimeException('DexGrid private directory is unavailable.');
        }
        if (is_link($directory) || !chmod($directory, 0750)) {
            throw new \RuntimeException('DexGrid private directory permissions could not be set.');
        }
    }

    private function cachedStats(array $select, array $where, array $params): array
    {
        $revision = $this->connection->executeQuery(
            'SELECT COUNT(*) AS total, COALESCE(MAX(modified), \'\') AS latest '
            . 'FROM resource WHERE resource_type=:item_type AND resource_class_id=:resource_class_id',
            [
                'item_type' => 'Omeka\\Entity\\Item',
                'resource_class_id' => $this->resourceClassId(),
            ]
        )->fetchAssociative();
        $key = hash('sha256', json_encode([
            (int) ($revision['total'] ?? 0),
            $revision['latest'] ?? '',
            $select,
            $where,
            $params,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $directory = dirname($this->qualityCachePath);
        $this->ensurePrivateDirectory($directory);
        $stream = fopen($this->qualityCachePath, 'c+');
        if ($stream === false) {
            throw new \RuntimeException('DexGrid quality cache is unavailable.');
        }
        try {
            if (!chmod($this->qualityCachePath, 0600)) {
                throw new \RuntimeException('DexGrid quality cache permissions could not be set.');
            }
            if (!flock($stream, LOCK_EX)) {
                throw new \RuntimeException('DexGrid quality cache lock failed.');
            }
            rewind($stream);
            $cache = json_decode(stream_get_contents($stream) ?: '{}', true);
            if (!is_array($cache)) {
                $cache = [];
            }
            $now = time();
            $entry = $cache[$key] ?? null;
            if (
                is_array($entry)
                && isset($entry['cached_at'], $entry['stats'])
                && $entry['cached_at'] >= $now - 60
                && is_array($entry['stats'])
            ) {
                return $entry['stats'];
            }
            $stats = $this->connection->executeQuery(
                'SELECT ' . implode(', ', $select)
                . ' FROM resource r ' . $this->qualityJoin()
                . ' WHERE ' . implode(' AND ', $where),
                $params
            )->fetchAssociative();
            if (!is_array($stats)) {
                throw new \RuntimeException('DexGrid quality query returned no result.');
            }
            $cache[$key] = ['cached_at' => $now, 'stats' => $stats];
            $cache = array_filter(
                $cache,
                static fn ($value) => is_array($value)
                    && isset($value['cached_at'])
                    && $value['cached_at'] >= $now - 300
            );
            if (count($cache) > 64) {
                $cache = array_slice($cache, -64, null, true);
            }
            rewind($stream);
            ftruncate($stream, 0);
            $encoded = json_encode($cache, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded === false || fwrite($stream, $encoded) !== strlen($encoded) || !fflush($stream)) {
                throw new \RuntimeException('DexGrid quality cache could not be written.');
            }
            return $stats;
        } finally {
            flock($stream, LOCK_UN);
            fclose($stream);
        }
    }

    private function hydrateItems(array $resources): array
    {
        if (!$resources) {
            return [];
        }
        $ids = array_map(static fn ($row) => (int) $row['id'], $resources);
        $placeholders = [];
        $params = [];
        $types = [];
        foreach ($ids as $index => $id) {
            $key = 'hydrate_id_' . $index;
            $placeholders[] = ':' . $key;
            $params[$key] = $id;
            $types[$key] = ParameterType::INTEGER;
        }
        $values = $this->connection->executeQuery(
            'SELECT resource_id, property_id, type, value, uri, is_public '
            . 'FROM value WHERE resource_id IN (' . implode(', ', $placeholders) . ') ORDER BY id',
            $params,
            $types
        )->fetchAllAssociative();
        $grouped = [];
        foreach ($values as $value) {
            $grouped[(int) $value['resource_id']][(int) $value['property_id']][] = [
                'type' => $value['type'],
                'value' => $value['value'],
                'uri' => $value['uri'],
                'is_public' => (bool) $value['is_public'],
            ];
        }
        $result = [];
        foreach ($resources as $resource) {
            $id = (int) $resource['id'];
            $properties = $grouped[$id] ?? [];
            $value = static function (int $property) use ($properties): array {
                return array_values(array_map(
                    static fn ($entry) => (string) ($entry['value'] ?? $entry['uri'] ?? ''),
                    $properties[$property] ?? []
                ));
            };
            $first = static fn (array $values): string => $values[0] ?? '';
            $result[] = [
                'id' => $id,
                'is_public' => (bool) $resource['is_public'],
                'title' => $first($value($this->propertyId('title'))) ?: $first($value($this->propertyId('title_dc'))),
                'provider' => $first($value($this->propertyId('provider'))),
                'category' => $first($value($this->propertyId('category'))),
                'level' => $first($value($this->propertyId('level'))),
                'credential' => $first($value($this->propertyId('credential'))),
                'language' => $first($value($this->propertyId('language'))),
                'duration' => $first($value($this->propertyId('duration'))),
                'keywords' => $value($this->propertyId('keywords')),
                'description' => $first($value($this->propertyId('description'))) ?: $first($value($this->propertyId('description_dc'))),
                'source_url' => $first($value($this->propertyId('source_url'))),
                'slug' => $first($value($this->propertyId('slug'))),
                'canonical' => $first($value($this->propertyId('canonical'))),
                'keywords_count' => (int) $resource['keywords_count'],
                'description_length' => (int) $resource['description_length'],
                'publisher' => (string) ($resource['publisher'] ?? ''),
                'is_free' => $this->booleanLabel($resource['is_free'] ?? null),
                'has_thumbnail' => $resource['thumbnail_id'] !== null ? 'Sí' : 'No',
                'created' => (string) $resource['created'],
                'modified' => $resource['modified'],
                'editor' => (string) ($resource['editor'] ?? ''),
            ];
        }
        return $result;
    }

    private function attachProposals(array $items): array
    {
        if (!$items) {
            return $items;
        }
        $ids = array_column($items, 'id');
        $proposals = $this->proposalStore->forItems($ids);
        if (!$proposals) {
            return $items;
        }
        $pending = array_filter($proposals, static fn ($proposal) => $proposal['status'] === 'pending');
        $manualOverrides = $pending ? $this->manualOverrideFields($ids) : [];
        $itemsById = [];
        foreach ($items as $index => $item) {
            $itemsById[(int) $item['id']] = $index;
            $items[$index]['proposals'] = [];
        }

        foreach ($proposals as $proposal) {
            $itemId = (int) $proposal['item_id'];
            if (!isset($itemsById[$itemId])) {
                continue;
            }
            $index = $itemsById[$itemId];
            $field = (string) $proposal['field_name'];
            $currentValue = $this->proposalCurrentValue($items[$index], $field);
            if (
                $proposal['status'] === 'pending'
                && $proposal['proposal_kind'] === 'field'
                && hash_equals((string) $proposal['proposed_hash'], ProposalStore::normHash($currentValue))
            ) {
                $this->proposalStore->markResolved((int) $proposal['id']);
                $proposal['status'] = 'applied';
                $proposal['previous_applied_value'] = null;
                $proposal['apply_group_id'] = null;
            }
            $proposal['stale'] = $proposal['status'] === 'pending'
                && ProposalStore::isStale($proposal, $currentValue);
            $proposal['manual_override'] = in_array(
                $field,
                $manualOverrides[$itemId] ?? [],
                true
            ) || ($field === 'lifecycle' && in_array('is_public', $manualOverrides[$itemId] ?? [], true));
            $proposal['diff_ops'] = ProposalStore::decodeJsonField(
                (string) $proposal['diff_ops_json'],
                'diff_ops_json'
            );
            $proposal['analysis_context'] = ProposalStore::decodeJsonField(
                (string) $proposal['analysis_context_json'],
                'analysis_context_json'
            );
            unset($proposal['diff_ops_json'], $proposal['analysis_context_json']);
            $proposal['current_value_now'] = $currentValue;
            $items[$index]['proposals'][] = $proposal;
        }
        return $items;
    }

    private const CATEGORY_ISCED_MAP = [
        "Administraci\u{00F3}n de Empresas y Derecho" => ["0311", "0411", "0412", "0413", "0414", "0415", "0416", "0417", "0421"],
        "Artes, Dise\u{00F1}o y Humanidades" => ["0211", "0212", "0213", "0214", "0215", "0221", "0222", "0223", "0232", "0731"],
        "Ciencia de Datos e Inteligencia Artificial" => ["0541", "0542", "0612", "0613"],
        "Ciencias Naturales, Matem\u{00E1}ticas y Estad\u{00ED}stica" => ["0021", "0511", "0512", "0521", "0522", "0531", "0532", "0533", "0541", "0542"],
        "Ciencias Sociales, Periodismo e Informaci\u{00F3}n" => ["0311", "0312", "0313", "0314", "0321", "0322", "0923"],
        "Competencias Digitales y Ofim\u{00E1}tica" => ["0011", "0415", "0611"],
        "Desarrollo Personal y Habilidades Transversales" => ["0031", "0313", "0417"],
        "Educaci\u{00F3}n y Pedagog\u{00ED}a" => ["0111", "0112", "0113", "0114", "0922"],
        "Hosteler\u{00ED}a, Turismo y Servicios" => ["1011", "1012", "1013", "1015", "1031", "1032", "1041"],
        "Idiomas" => ["0231", "0232"],
        "Ingenier\u{00ED}a, Industria y Construcci\u{00F3}n" => ["0711", "0712", "0713", "0714", "0715", "0716", "0721", "0722", "0723", "0724", "0731", "0732", "1022"],
        "Marketing Digital y Comercio Electr\u{00F3}nico" => ["0211", "0414", "0416"],
        "Programaci\u{00F3}n y Desarrollo de Software" => ["0612", "0613"],
        "Redes, Cloud y Ciberseguridad" => ["0612", "0613", "0714"],
        "Salud y Bienestar" => ["0911", "0912", "0913", "0914", "0915", "0916", "0917", "0921", "0922", "0923", "1014", "1021", "1022"],
        "Sostenibilidad, Medio Ambiente y Agroalimentaci\u{00F3}n" => ["0521", "0522", "0532", "0712", "0721", "0811", "0812", "0821", "0831", "0841", "1021"],
        "Tecnolog\u{00ED}as de la Informaci\u{00F3}n y la Comunicaci\u{00F3}n (General)" => ["0611", "0612", "0613", "0714"],
    ];

    public static function categoryMatchesIsced(string $category, ?string $iscedCode): ?bool
    {
        $code = trim((string) $iscedCode);
        if ($code === '' || !isset(self::CATEGORY_ISCED_MAP[$category])) {
            return null;
        }
        return in_array($code, self::CATEGORY_ISCED_MAP[$category], true);
    }

    private function hasDexProfilesAudit(): bool
    {
        if ($this->dexProfilesAuditReady !== null) {
            return $this->dexProfilesAuditReady;
        }
        try {
            $count = (int) $this->connection->executeQuery(
                "SELECT COUNT(*) FROM information_schema.columns "
                . "WHERE table_schema = DATABASE() AND table_name = 'dexprofiles_items' "
                . "AND column_name IN ('audit_verdict', 'isced_f_code', 'audit_json')"
            )->fetchOne();
            $this->dexProfilesAuditReady = ($count === 3);
        } catch (\Throwable) {
            $this->dexProfilesAuditReady = false;
        }
        return $this->dexProfilesAuditReady;
    }

    private function categoryConsensusSqlCondition(bool $expectMatch): string
    {
        if (!$this->hasDexProfilesAudit()) {
            return '1=0';
        }
        $branches = [];
        foreach (self::CATEGORY_ISCED_MAP as $category => $codes) {
            $quotedCategory = $this->connection->quote($category);
            $quotedCodes = implode(',', array_map([$this->connection, 'quote'], $codes));
            $branches[] = "WHEN {$quotedCategory} THEN dp.isced_f_code IN ({$quotedCodes})";
        }
        $caseExpr = 'CASE p.proposed_value ' . implode(' ', $branches) . ' ELSE FALSE END';
        $predicate = $expectMatch ? "({$caseExpr})" : "NOT ({$caseExpr})";
        return "p.status='pending' AND p.proposal_kind='field' AND p.field_name='category' "
            . "AND EXISTS (SELECT 1 FROM dexprofiles_items dp "
            . "WHERE dp.item_id=p.item_id AND dp.audit_verdict='course' "
            . "AND dp.isced_f_code IS NOT NULL AND dp.isced_f_code<>'' AND {$predicate})";
    }

    private function attachAuditSignals(array $items): array
    {
        if (!$items || !$this->hasDexProfilesAudit()) {
            return $items;
        }
        $ids = array_values(array_unique(array_filter(
            array_map(static fn ($item) => (int) ($item['id'] ?? 0), $items),
            static fn ($id) => $id > 0
        )));
        if (!$ids) {
            return $items;
        }
        try {
            [$placeholders, $params, $types] = $this->integerParameters($ids, 'audit_id');
            $placeholderSql = implode(', ', $placeholders);
            $rows = $this->connection->executeQuery(
                "SELECT item_id, audit_verdict, audit_score, resource_granularity, non_course_category, "
                . "bloom_peak, estimated_hours, isced_f_code, garbage_exempt, audit_json "
                . "FROM dexprofiles_items WHERE item_id IN ({$placeholderSql})",
                $params,
                $types
            )->fetchAllAssociative();
        } catch (\Throwable $exception) {
            error_log('DexGrid audit overlay skipped: ' . get_class($exception) . ': ' . $exception->getMessage());
            return $items;
        }
        if (!$rows) {
            return $items;
        }
        $byId = [];
        foreach ($rows as $row) {
            $itemId = (int) $row['item_id'];
            $verdict = trim((string) ($row['audit_verdict'] ?? ''));
            if ($verdict === '') {
                continue;
            }
            $decoded = is_string($row['audit_json'] ?? null) && $row['audit_json'] !== ''
                ? json_decode($row['audit_json'], true)
                : null;
            $iscedCode = trim((string) ($row['isced_f_code'] ?? ''));
            $iscedLabel = is_array($decoded) ? trim((string) ($decoded['isced_f_label'] ?? '')) : '';
            $pacing = is_array($decoded) ? trim((string) ($decoded['pacing'] ?? '')) : '';
            $hoursSource = is_array($decoded) ? trim((string) ($decoded['hours_source'] ?? '')) : '';
            $byId[$itemId] = [
                'verdict' => $verdict,
                'score' => $row['audit_score'] !== null ? (int) $row['audit_score'] : null,
                'granularity' => trim((string) ($row['resource_granularity'] ?? '')),
                'non_course_category' => trim((string) ($row['non_course_category'] ?? '')),
                'bloom_peak' => trim((string) ($row['bloom_peak'] ?? '')),
                'estimated_hours' => $row['estimated_hours'] !== null ? (float) $row['estimated_hours'] : null,
                'hours_source' => $hoursSource,
                'pacing' => $pacing,
                'isced_f_code' => $iscedCode,
                'isced_f_label' => $iscedLabel,
                'garbage_exempt' => (bool) ($row['garbage_exempt'] ?? false),
            ];
        }
        foreach ($items as $index => $item) {
            $itemId = (int) ($item['id'] ?? 0);
            if (!isset($byId[$itemId])) {
                continue;
            }
            $audit = $byId[$itemId];
            $items[$index]['course_audit'] = $audit;
            if (!empty($items[$index]['proposals']) && is_array($items[$index]['proposals'])) {
                foreach ($items[$index]['proposals'] as $pIndex => $proposal) {
                    if (($proposal['field_name'] ?? '') !== 'category') {
                        continue;
                    }
                    $match = self::categoryMatchesIsced(
                        (string) ($proposal['proposed_value'] ?? ''),
                        $audit['isced_f_code']
                    );
                    $items[$index]['proposals'][$pIndex]['flash_isced_code'] = $audit['isced_f_code'];
                    $items[$index]['proposals'][$pIndex]['flash_isced_label'] = $audit['isced_f_label'];
                    $items[$index]['proposals'][$pIndex]['flash_consensus'] = $match === null
                        ? null
                        : ($match ? 'agree' : 'diverge');
                }
            }
        }
        return $items;
    }

    private function manualOverrideFields(array $itemIds): array
    {
        $response = $this->callRunner('/dexgrid/batches', null, 200);
        if (
            !$response instanceof JsonModel
            || $this->getResponse()->getStatusCode() !== 200
            || !is_array($response->getVariable('batches'))
        ) {
            throw new \RuntimeException('DexGrid curation history is unavailable.');
        }
        $wanted = array_fill_keys(array_map('intval', $itemIds), true);
        $overrides = [];
        foreach ($response->getVariable('batches') as $batch) {
            if (!is_array($batch) || ($batch['rollback']['status'] ?? null) === 'complete') {
                continue;
            }
            foreach ($batch['changes'] ?? [] as $change) {
                $itemId = filter_var($change['item_id'] ?? null, FILTER_VALIDATE_INT);
                if (
                    !$itemId || !isset($wanted[$itemId]) || empty($change['applied'])
                    || !is_array($change['fields'] ?? null)
                ) {
                    continue;
                }
                foreach ($change['fields'] as $field) {
                    if (is_string($field)) {
                        $overrides[$itemId][] = $field;
                    }
                }
            }
        }
        foreach ($overrides as &$fields) {
            $fields = array_values(array_unique($fields));
        }
        unset($fields);
        return $overrides;
    }

    private function proposalCurrentValue(array $item, string $field): string
    {
        if ($field === 'lifecycle') {
            return $item['is_public'] ? 'public' : 'private';
        }
        return (string) ($item[$field] ?? '');
    }

    private function booleanLabel($value): string
    {
        $normalized = mb_strtolower(trim((string) $value));
        if (in_array($normalized, ['1', 'true', 'yes', 'sí', 'si'], true)) {
            return 'Sí';
        }
        if (in_array($normalized, ['', '0', 'false', 'no'], true)) {
            return 'No';
        }
        return (string) $value;
    }

    private function queryString(array $query, string $key, int $maximum): string
    {
        $value = $query[$key] ?? '';
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $maximum) {
            throw new \InvalidArgumentException('Invalid query parameter.');
        }
        return $value;
    }

    private function jsonError(int $status, string $error): JsonModel
    {
        $this->getResponse()->setStatusCode($status);
        return new JsonModel(['error' => $error]);
    }

    private function forbidden(): JsonModel
    {
        return $this->jsonError(403, 'forbidden');
    }
}
