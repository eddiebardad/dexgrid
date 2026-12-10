<?php
namespace DexGrid;

return [
    'controllers' => [
        'factories' => [
            'DexGrid\Controller\Admin\Index' => Service\Controller\Admin\IndexControllerFactory::class,
            'DexGrid\Controller\Api\Proposals' => Service\Controller\Api\ProposalsControllerFactory::class,
        ],
    ],
    'navigation' => [
        'AdminModule' => [
            [
                'label' => 'DexGrid',
                'route' => 'admin/dex-grid',
                'resource' => 'DexGrid\Controller\Admin\Index',
                'privilege' => 'index',
            ],
        ],
    ],
    'router' => [
        'routes' => [
            'admin' => [
                'child_routes' => [
                    'dex-grid' => [
                        'type' => \Laminas\Router\Http\Literal::class,
                        'options' => [
                            'route' => '/dex-grid',
                            'defaults' => [
                                '__NAMESPACE__' => 'DexGrid\Controller\Admin',
                                'controller' => 'index',
                                'action' => 'index',
                            ],
                        ],
                        'may_terminate' => true,
                        'child_routes' => [
                            'default' => [
                                'type' => \Laminas\Router\Http\Segment::class,
                                'options' => [
                                    'route' => '/:action',
                                    'constraints' => [
                                        'action' => 'items|vocabularies|csrf|dry-run|apply|rollback|job-status|batches|active-job|parse-loader|export|import-proposals|proposal-dismiss|proposal-complete|proposal-undo',
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'dexgrid-proposals-api' => [
                        'type' => \Laminas\Router\Http\Literal::class,
                        'options' => [
                            'route' => '/dexgrid-api/proposals',
                            'defaults' => [
                                '__NAMESPACE__' => '',
                                '__KEYAUTH__' => true,
                                '__ADMIN__' => false,
                                'controller' => 'DexGrid\Controller\Api\Proposals',
                                'action' => 'import',
                            ],
                        ],
                        'may_terminate' => true,
                    ],
                ],
            ],
        ],
    ],
    'view_manager' => [
        'template_path_stack' => [
            dirname(__DIR__) . '/view',
        ],
    ],
];
