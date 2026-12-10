<?php
namespace DexGrid\Service\Controller\Admin;

use DexGrid\Controller\Admin\IndexController;
use DexGrid\Service\ProposalStore;
use Interop\Container\ContainerInterface;
use Laminas\ServiceManager\Factory\FactoryInterface;

class IndexControllerFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $services, $requestedName, ?array $options = null)
    {
        $config = $services->get('Config');
        $dexgrid = is_array($config['dexgrid'] ?? null) ? $config['dexgrid'] : [];
        $temporaryDirectory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR . 'dexgrid-' . getmyuid();
        return new IndexController(
            $services->get('Omeka\Connection'),
            $this->configuredPath($dexgrid, 'socket_path', 'DEXGRID_SOCKET_PATH', '/run/dexgrid'),
            $this->configuredPath(
                $dexgrid,
                'quality_cache_path',
                'DEXGRID_QUALITY_CACHE_PATH',
                $temporaryDirectory . DIRECTORY_SEPARATOR . 'quality-cache.json'
            ),
            $this->configuredPath($dexgrid, 'temp_dir', 'DEXGRID_TEMP_DIR', $temporaryDirectory),
            new ProposalStore($services->get('Omeka\Connection'))
        );
    }

    private function configuredPath(array $config, string $key, string $environment, string $default): string
    {
        $path = $config[$key] ?? null;
        if (!is_string($path) || $path === '') {
            $path = getenv($environment);
        }
        if (!is_string($path) || $path === '') {
            $path = $default;
        }
        if ($path[0] !== DIRECTORY_SEPARATOR || str_contains($path, "\0")) {
            throw new \RuntimeException('DexGrid path configuration must be absolute.');
        }
        return $path;
    }
}
