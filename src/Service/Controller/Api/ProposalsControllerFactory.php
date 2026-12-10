<?php
namespace DexGrid\Service\Controller\Api;

use DexGrid\Controller\Api\ProposalsController;
use DexGrid\Service\ProposalStore;
use Interop\Container\ContainerInterface;
use Laminas\ServiceManager\Factory\FactoryInterface;

class ProposalsControllerFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $services, $requestedName, ?array $options = null)
    {
        return new ProposalsController(
            new ProposalStore($services->get('Omeka\Connection')),
            $services->get('Omeka\EntityManager'),
            $services->get('Omeka\Acl')
        );
    }
}
