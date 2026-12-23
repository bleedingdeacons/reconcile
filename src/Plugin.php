<?php

declare(strict_types=1);

namespace Reconcile;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Reconcile\Group\GroupExporter;
use Reconcile\Group\GroupExportHandler;
use Reconcile\Group\GroupImporter;
use Reconcile\Group\GroupImportHandler;
use Reconcile\Group\GroupLookup;
use Reconcile\Member\MemberExporter;
use Reconcile\Member\MemberExportHandler;
use Reconcile\Member\MemberImporter;
use Reconcile\Member\MemberImportHandler;
use Reconcile\Position\PositionExporter;
use Reconcile\Position\PositionExportHandler;
use Reconcile\Position\PositionImporter;
use Reconcile\Position\PositionImportHandler;
use Reconcile\Position\PositionLookup;
use Psr\Container\ContainerInterface;
use Reconcile\Admin\GroupsAdmin;
use Reconcile\Admin\MembersAdmin;
use Reconcile\Admin\PositionsAdmin;
use Unity\Contacts\Interfaces\ContactFactory;
use Unity\Core\Interfaces\PostTypes;
use Unity\Groups\Interfaces\GroupContactWriter;
use Unity\Groups\Interfaces\GroupFactory;
use Unity\Groups\Interfaces\GroupRepository;
use Unity\Members\Interfaces\MemberFactory;
use Unity\Members\Interfaces\MemberFinder;
use Unity\Members\Interfaces\MemberRepository;
use Unity\Members\Interfaces\MemberRevisor;
use Unity\Positions\Interfaces\PositionFactory;
use Unity\Positions\Interfaces\PositionRepository;

/**
 * Main Plugin Class
 *
 * Initialises admin pages and import services using Unity's container.
 *
 * Menu registration happens early (via registerMenus) to guarantee the
 * admin_menu hook has not yet fired. AJAX handlers are wired later
 * (via init) once Unity's container is available.
 */
class Plugin
{
    use \Scribe\HasLogger;

    protected static function logChannel(): string
    {
        return 'reconcile';
    }

    private static ?ContainerInterface $container = null;
    private static ?MembersAdmin $memberAdminPage = null;
    private static ?GroupsAdmin $groupAdminPage = null;
    private static ?PositionsAdmin $positionAdminPage = null;

    // The six AJAX handlers are deliberately not held in properties. Each
    // registers its own WordPress hooks, and $wp_filter holds the callable —
    // so the objects stay alive without a reference here, and nothing ever
    // read these back. The admin page objects above are different: they are
    // read again in addMenuPages().

    /**
     * Register the top-level Reconcile menu and submenu pages.
     *
     * Called early — before unity/loaded — so the menu is guaranteed
     * to appear regardless of when Unity finishes initialising.
     */
    public static function registerMenus(): void
    {
        if (!is_admin()) {
            return;
        }

        self::$memberAdminPage = new MembersAdmin();
        self::$memberAdminPage->register();

        self::$groupAdminPage = new GroupsAdmin();
        self::$groupAdminPage->register();

        self::$positionAdminPage = new PositionsAdmin();
        self::$positionAdminPage->register();

        add_action('admin_menu', [self::class, 'addMenuPages']);
    }

    /**
     * WordPress admin_menu callback — creates the top-level menu and submenus.
     */
    public static function addMenuPages(): void
    {
        // The three page objects are constructed together in init(). If init()
        // never ran there is nothing to render, so registering menu entries
        // pointing at nothing would only produce blank screens.
        if (
            self::$memberAdminPage === null
            || self::$groupAdminPage === null
            || self::$positionAdminPage === null
        ) {
            return;
        }

        // Top-level menu
        add_menu_page(
            __('Reconcile', 'reconcile'),
            __('Reconcile', 'reconcile'),
            'manage_options',
            'reconcile',
            [self::$memberAdminPage, 'renderPage'],
            'dashicons-update',
            30
        );

        // First submenu replaces the auto-generated top-level duplicate
        add_submenu_page(
            'reconcile',
            __('Reconcile — Members', 'reconcile'),
            __('Members', 'reconcile'),
            'manage_options',
            'reconcile',
            [self::$memberAdminPage, 'renderPage']
        );

        // Group submenu
        add_submenu_page(
            'reconcile',
            __('Reconcile — Groups', 'reconcile'),
            __('Groups', 'reconcile'),
            'manage_options',
            'reconcile-groups',
            [self::$groupAdminPage, 'renderPage']
        );

        // Position submenu
        add_submenu_page(
            'reconcile',
            __('Reconcile — Positions', 'reconcile'),
            __('Positions', 'reconcile'),
            'manage_options',
            'reconcile-positions',
            [self::$positionAdminPage, 'renderPage']
        );
    }

    /**
     * Check if Unity plugin is active and has required interfaces
     */
    public static function unityIsAvailable(): bool
    {
        return interface_exists('Unity\\Core\\Interfaces\\Container')
            && class_exists('Unity\\Core\\UnityServiceProvider');
    }

    /**
     * Check if Unity's member interfaces are available
     */
    public static function unityMembersAvailable(): bool
    {
        return interface_exists('Unity\\Members\\Interfaces\\MemberFactory')
            && interface_exists('Unity\\Members\\Interfaces\\Member')
            && interface_exists('Unity\\Members\\Interfaces\\MemberRepository');
    }

    /**
     * Check if Unity's group interfaces are available
     */
    public static function unityGroupsAvailable(): bool
    {
        return interface_exists('Unity\\Groups\\Interfaces\\GroupFactory')
            && interface_exists('Unity\\Groups\\Interfaces\\Group')
            && interface_exists('Unity\\Groups\\Interfaces\\GroupRepository');
    }

    /**
     * Check if Unity's position interfaces are available
     */
    public static function unityPositionsAvailable(): bool
    {
        return interface_exists('Unity\\Positions\\Interfaces\\PositionFactory')
            && interface_exists('Unity\\Positions\\Interfaces\\Position')
            && interface_exists('Unity\\Positions\\Interfaces\\PositionRepository');
    }

    /**
     * Check if Unity's contact interfaces are available
     */
    public static function unityContactsAvailable(): bool
    {
        return interface_exists('Unity\\Contacts\\Interfaces\\ContactFactory')
            && interface_exists('Unity\\Contacts\\Interfaces\\Contact');
    }

    /**
     * Initialise import services with Unity's container.
     *
     * Called from the unity/loaded hook once the container is ready.
     * Registers all Reconcile services (lookups, importers, exporters,
     * and AJAX handlers) into Unity's DI container before wiring hooks.
     */
    public static function init(ContainerInterface $container): void
    {
        self::$container = $container;

        if (!is_admin()) {
            return;
        }

        self::registerServices($container);
        self::registerHandlers($container);

        self::logDebug('Initialised', ['version' => defined('RECONCILE_VERSION') ? RECONCILE_VERSION : 'unknown']);
    }

    /**
     * The post types Unity says its models are stored as.
     *
     * Null on a site whose Unity or tsml-for-unity is too old to say. Callers
     * then use the names every tsml-for-unity has given them.
     */
    private static function postTypes(ContainerInterface $container): ?PostTypes
    {
        $postTypes = $container->has(PostTypes::class) ? $container->get(PostTypes::class) : null;

        return $postTypes instanceof PostTypes ? $postTypes : null;
    }

    /**
     * Register all Reconcile service definitions into the container.
     */
    private static function registerServices(ContainerInterface $container): void
    {
        // --- Lookups ---
        $container->register(GroupLookup::class, function (ContainerInterface $c) {
            return new GroupLookup(
                $c->get(GroupRepository::class)
            );
        });

        $container->register(PositionLookup::class, function (ContainerInterface $c) {
            return new PositionLookup(
                $c->get(PositionRepository::class)
            );
        });

        // --- Group services ---
        $container->register(GroupImporter::class, function (ContainerInterface $c) {
            return new GroupImporter(
                $c->get(GroupRepository::class),
                $c->get(GroupFactory::class),
                $c->get(ContactFactory::class),
                $c->has(GroupContactWriter::class) ? $c->get(GroupContactWriter::class) : null,
                self::postTypes($c)?->group() ?? 'tsml_group'
            );
        });

        $container->register(GroupExporter::class, function (ContainerInterface $c) {
            return new GroupExporter(
                $c->get(GroupRepository::class)
            );
        });

        // --- Member services ---
        $container->register(MemberImporter::class, function (ContainerInterface $c) {
            return new MemberImporter(
                $c->get(MemberRepository::class),
                $c->has(MemberFinder::class) ? $c->get(MemberFinder::class) : null,
                $c->get(MemberFactory::class),
                $c->get(GroupLookup::class),
                $c->get(PositionLookup::class),
                self::postTypes($c)?->member() ?? 'intergroup-member',
                $c->has(MemberRevisor::class) ? $c->get(MemberRevisor::class) : null
            );
        });

        $container->register(MemberExporter::class, function (ContainerInterface $c) {
            return new MemberExporter(
                $c->get(MemberRepository::class),
                $c->get(GroupRepository::class),
                $c->get(PositionRepository::class)
            );
        });

        // --- Position services ---
        $container->register(PositionImporter::class, function (ContainerInterface $c) {
            return new PositionImporter(
                $c->get(PositionRepository::class),
                $c->get(PositionFactory::class),
                self::postTypes($c)?->position() ?? 'intergroup-position'
            );
        });

        $container->register(PositionExporter::class, function (ContainerInterface $c) {
            return new PositionExporter(
                $c->get(PositionRepository::class)
            );
        });

        // --- AJAX Handlers ---
        $container->register(GroupImportHandler::class, function (ContainerInterface $c) {
            return new GroupImportHandler(
                $c->get(GroupImporter::class)
            );
        });

        $container->register(GroupExportHandler::class, function (ContainerInterface $c) {
            return new GroupExportHandler(
                $c->get(GroupExporter::class)
            );
        });

        $container->register(MemberImportHandler::class, function (ContainerInterface $c) {
            return new MemberImportHandler(
                $c->get(MemberImporter::class)
            );
        });

        $container->register(MemberExportHandler::class, function (ContainerInterface $c) {
            return new MemberExportHandler(
                $c->get(MemberExporter::class)
            );
        });

        $container->register(PositionImportHandler::class, function (ContainerInterface $c) {
            return new PositionImportHandler(
                $c->get(PositionImporter::class)
            );
        });

        $container->register(PositionExportHandler::class, function (ContainerInterface $c) {
            return new PositionExportHandler(
                $c->get(PositionExporter::class)
            );
        });
    }

    /**
     * Retrieve all AJAX handlers from the container and register their hooks.
     */
    private static function registerHandlers(ContainerInterface $container): void
    {
        $container->get(MemberImportHandler::class)->register();
        $container->get(MemberExportHandler::class)->register();
        $container->get(GroupImportHandler::class)->register();
        $container->get(GroupExportHandler::class)->register();
        $container->get(PositionImportHandler::class)->register();
        $container->get(PositionExportHandler::class)->register();
    }

    /**
     * Get the Unity dependency container
     */
    public static function getContainer(): ?ContainerInterface
    {
        return self::$container;
    }

    /**
     * Get the MemberRepository from Unity's container
     */
    public static function getMemberRepository(): ?MemberRepository
    {
        if (self::$container === null || !self::unityMembersAvailable()) {
            return null;
        }

        try {
            return self::$container->get(MemberRepository::class);
        } catch (\Exception $e) {
            \Reconcile\Plugin::logError('Reconcile: Could not resolve MemberRepository: ' . $e->getMessage(), ['exception' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            return null;
        }
    }

    /**
     * Get the MemberFactory from Unity's container
     */
    public static function getMemberFactory(): ?MemberFactory
    {
        if (self::$container === null || !self::unityMembersAvailable()) {
            return null;
        }

        try {
            return self::$container->get(MemberFactory::class);
        } catch (\Exception $e) {
            \Reconcile\Plugin::logError('Reconcile: Could not resolve MemberFactory: ' . $e->getMessage(), ['exception' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            return null;
        }
    }

    /**
     * Get the GroupRepository from Unity's container
     */
    public static function getGroupRepository(): ?GroupRepository
    {
        if (self::$container === null || !self::unityGroupsAvailable()) {
            return null;
        }

        try {
            return self::$container->get(GroupRepository::class);
        } catch (\Exception $e) {
            \Reconcile\Plugin::logError('Reconcile: Could not resolve GroupRepository: ' . $e->getMessage(), ['exception' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            return null;
        }
    }

    /**
     * Get the GroupFactory from Unity's container
     */
    public static function getGroupFactory(): ?GroupFactory
    {
        if (self::$container === null || !self::unityGroupsAvailable()) {
            return null;
        }

        try {
            return self::$container->get(GroupFactory::class);
        } catch (\Exception $e) {
            \Reconcile\Plugin::logError('Reconcile: Could not resolve GroupFactory: ' . $e->getMessage(), ['exception' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            return null;
        }
    }

    /**
     * Get the ContactFactory from Unity's container
     */
    public static function getContactFactory(): ?ContactFactory
    {
        if (self::$container === null || !self::unityContactsAvailable()) {
            return null;
        }

        try {
            return self::$container->get(ContactFactory::class);
        } catch (\Exception $e) {
            \Reconcile\Plugin::logError('Reconcile: Could not resolve ContactFactory: ' . $e->getMessage(), ['exception' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            return null;
        }
    }

    /**
     * Get the PositionRepository from Unity's container
     */
    public static function getPositionRepository(): ?PositionRepository
    {
        if (self::$container === null || !self::unityPositionsAvailable()) {
            return null;
        }

        try {
            return self::$container->get(PositionRepository::class);
        } catch (\Exception $e) {
            \Reconcile\Plugin::logError('Reconcile: Could not resolve PositionRepository: ' . $e->getMessage(), ['exception' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            return null;
        }
    }

    /**
     * Get the PositionFactory from Unity's container
     */
    public static function getPositionFactory(): ?PositionFactory
    {
        if (self::$container === null || !self::unityPositionsAvailable()) {
            return null;
        }

        try {
            return self::$container->get(PositionFactory::class);
        } catch (\Exception $e) {
            \Reconcile\Plugin::logError('Reconcile: Could not resolve PositionFactory: ' . $e->getMessage(), ['exception' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            return null;
        }
    }
}
