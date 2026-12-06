<?php
namespace DexGrid;

use Laminas\Mvc\MvcEvent;
use Laminas\ServiceManager\ServiceLocatorInterface;
use Omeka\Module\AbstractModule;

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
            ['index', 'items', 'vocabularies', 'csrf', 'dry-run', 'apply', 'rollback', 'job-status', 'batches', 'active-job', 'parse-loader', 'export']
        );
    }
}
