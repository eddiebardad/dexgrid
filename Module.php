<?php
namespace DexGrid;

use Laminas\Mvc\MvcEvent;
use Laminas\ServiceManager\ServiceLocatorInterface;
use Omeka\Module\AbstractModule;
use DexGrid\Service\ProposalStore;

require_once __DIR__ . '/src/Service/ProposalStore.php';
require_once __DIR__ . '/src/Service/LifecyclePolicy.php';

class Module extends AbstractModule
{
    public function getConfig()
    {
        return include __DIR__ . '/config/module.config.php';
    }

    public function onBootstrap(MvcEvent $event)
    {
        parent::onBootstrap($event);
        $acl = $this->getServiceLocator()->get('Omeka\Acl');
        $acl->allow(
            ['global_admin', 'site_admin'],
            'DexGrid\Controller\Admin\Index',
            [
                'index', 'items', 'vocabularies', 'csrf', 'dry-run', 'apply', 'rollback',
                'job-status', 'batches', 'active-job', 'parse-loader', 'export',
                'import-proposals', 'proposal-dismiss', 'proposal-complete', 'proposal-undo',
            ]
        );
        $acl->allow(null, 'DexGrid\Controller\Api\Proposals', 'import');
    }

    public function install(ServiceLocatorInterface $serviceLocator)
    {
        $this->ensureProposalTable($serviceLocator);
    }

    public function upgrade($oldVersion, $newVersion, ServiceLocatorInterface $serviceLocator)
    {
        $this->ensureProposalTable($serviceLocator);
    }

    private function ensureProposalTable(ServiceLocatorInterface $serviceLocator): void
    {
        (new ProposalStore($serviceLocator->get('Omeka\Connection')))->ensureSchema();
    }
}
