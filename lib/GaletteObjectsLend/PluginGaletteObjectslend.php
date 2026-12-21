<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend;

use DI\Attribute\Inject;
use Galette\Access\AccessControl;
use Galette\Access\Permission;
use Galette\Core\Authentication;
use Galette\Core\Db;
use Galette\Core\Login;
use Galette\Core\Preferences;
use Galette\Core\Plugins\ConsoleCommandsProviderInterface;
use Galette\Core\Plugins\DashboardProviderInterface;
use Galette\Core\Plugins\InstallableInterface;
use Galette\Core\Plugins\MemberActionProviderInterface;
use Galette\Core\Plugins\MenuProviderInterface;
use Galette\Core\Plugins\PermissionsProviderInterface;
use Galette\Core\Plugins\PreferencesProviderInterface;
use Galette\Core\Plugins\ScheduledTasksProviderInterface;
use Galette\Core\Plugins\TextsProviderInterface;
use Galette\Core\GalettePlugin;
use Galette\Entity\Adherent;
use GaletteObjectsLend\Entity\LendObject;
use GaletteObjectsLend\Entity\LendCategory;
use GaletteObjectsLend\Entity\LendRent;
use GaletteObjectsLend\Repository\Objects;
use GaletteObjectsLend\Repository\Rents;

/**
 * Plugin Galette Objects Lend
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

class PluginGaletteObjectslend extends GalettePlugin implements InstallableInterface, MenuProviderInterface, DashboardProviderInterface, MemberActionProviderInterface, PreferencesProviderInterface, PermissionsProviderInterface, TextsProviderInterface, ConsoleCommandsProviderInterface, ScheduledTasksProviderInterface
{
    #[Inject]
    private readonly Db $zdb; //@phpstan-ignore property.uninitializedReadonly, property.onlyRead (injected from DI)
    #[Inject]
    private readonly Login $login; //@phpstan-ignore property.uninitializedReadonly, property.onlyRead (injected from DI)
    #[Inject]
    private readonly Preferences $preferences; //@phpstan-ignore property.uninitializedReadonly, property.onlyRead (injected from DI)
    #[Inject]
    private readonly AccessControl $accessControl; //@phpstan-ignore property.uninitializedReadonly, property.onlyRead (injected from DI)

    /**
     * Get the permissions of the plugin
     *
     * Objects are not attached to groups: permissions are granted on every object, or on none.
     * Members borrow and give back objects as plugin preferences allow, without any permission.
     *
     * @return array<Permission>
     */
    public function getPermissions(): array
    {
        return [
            new Permission(
                name: 'objectslend:edit',
                label: _T('Create, edit and print objects', 'objectslend'),
                level: Authentication::ACCESS_STAFF,
                group: false
            ),
            new Permission(
                name: 'objectslend:lend',
                label: _T('Lend objects to members, give them back and see their history', 'objectslend'),
                level: Authentication::ACCESS_STAFF,
                group: false
            ),
            new Permission(
                name: 'objectslend:configure',
                label: _T('Manage objects categories and storage locations', 'objectslend'),
                level: Authentication::ACCESS_STAFF,
                group: false
            ),
            new Permission(
                name: 'objectslend:remove',
                label: _T('Remove objects, categories and storage locations', 'objectslend'),
                level: Authentication::ACCESS_ADMIN,
                group: false
            )
        ];
    }

    /**
     * Extra menus entries
     *
     * @return array<string, string|array<string,mixed>>
     */
    public function getMenus(): array
    {
        $menus = [];

        $menus['galetteplugin_objectslends'] = [
            'title' => _T("Objects lend", "objectslend"),
            'icon' => 'briefcase',
            'items' => [
                [
                    'label' => _T("Objects list", "objectslend"),
                    'route' => [
                        'name' => 'objectslend_objects',
                        'aliases' => [
                            'objectslend_object_add',
                            'objectslend_object_edit',
                            'objectslend_object',
                            'objectslend_object_take'
                        ]
                    ]
                ],
            ]
        ];

        if ($this->hasOwnBorrowings()) {
            $menus['galetteplugin_objectslends']['items'][] = [
                'label' => _T("My borrowings", "objectslend"),
                'route' => $this->borrowingsRoute((int)$this->login->id)
            ];
        }

        if ($this->accessControl->can('objectslend:lend')) {
            $objects = new Objects(zdb: $this->zdb, preferences: $this->preferences, login: $this->login);
            $nb_overdue = $objects->countOverdue();
            $menus['galetteplugin_objectslends']['items'][] = [
                'label' => $nb_overdue > 0
                    ? sprintf(_T("Overdue borrowings (%1\$d)", "objectslend"), $nb_overdue)
                    : _T("Overdue borrowings", "objectslend"),
                'route' => [
                    'name' => 'objectslend_objects_overdue'
                ]
            ];

            //requests left once staff stopped accepting them still have to be answered
            $nb_requests = (new Rents($this->zdb))->countRequests();
            if ($nb_requests > 0 || (new LendPreferences($this->preferences))->isEnabled(LendPreferences::VALIDATE_REQUESTS)) {
                $menus['galetteplugin_objectslends']['items'][] = [
                    'label' => $nb_requests > 0
                        ? sprintf(_T("Requests to accept (%1\$d)", "objectslend"), $nb_requests)
                        : _T("Requests to accept", "objectslend"),
                    'route' => [
                        'name' => 'objectslend_requests'
                    ]
                ];
            }

            $menus['galetteplugin_objectslends']['items'][] = [
                'label' => _T("Lend statistics", "objectslend"),
                'route' => [
                    'name' => 'objectslend_statistics'
                ]
            ];
        }

        if ($this->accessControl->can('objectslend:configure')) {
            $menus['galetteplugin_objectslends']['items'][] = [
                'label' => _T("Storage locations", "objectslend"),
                'route' => [
                    'name' => 'objectslend_locations',
                    'aliases' => ['objectslend_location_add', 'objectslend_location_edit']
                ]
            ];
        }

        //settings go to the configuration menu, among other plugins ones:
        //named after the plugin, not just "Preferences"
        $settings = [];
        if ($this->login->isAdmin()) {
            $settings[] = [
                'label' => _T("Objects lend", "objectslend"),
                'title' => _T("Preferences", "objectslend"),
                'keywords' => [_T("Preferences", "objectslend")],
                'route' => [
                    'name' => 'objectslend_preferences'
                ]
            ];
        }
        if ($this->accessControl->can('objectslend:configure')) {
            $settings[] = [
                'label' => _T("Object categories", "objectslend"),
                'route' => [
                    'name' => 'objectslend_categories',
                    'aliases' => ['objectslend_category_add', 'objectslend_category_edit']
                ]
            ];
        }
        if (count($settings) > 0) {
            $menus['configuration'] = [
                'title' => _T("Objects lend", "objectslend"),
                'items' => $settings
            ];
        }

        return $menus;
    }

    /**
     * Can logged-in user borrow objects themselves? Superadmin is no member
     */
    private function hasOwnBorrowings(): bool
    {
        return $this->login->isLogged() && !$this->login->isSuperAdmin() && $this->login->id !== null;
    }

    /**
     * Route to the borrowings page of a member
     *
     * @param int $member_id Member ID
     *
     * @return array<string, mixed>
     */
    private function borrowingsRoute(int $member_id): array
    {
        return [
            'name' => 'objectslend_member_borrowings',
            'args' => ['id' => $member_id]
        ];
    }

    /**
     * Get current logged-in user dashboards
     *
     * @return array<int, string|array<string,mixed>>
     */
    public function getMyDashboards(): array
    {
        if (!$this->hasOwnBorrowings()) {
            return [];
        }
        return [
            [
                'label' => _T("My borrowings", "objectslend"),
                'route' => $this->borrowingsRoute((int)$this->login->id),
                'icon' => 'package'
            ]
        ];
    }

    /**
     * Get dashboards
     *
     * @return array<int, string|array<string,mixed>>
     */
    public function getDashboards(): array
    {
        return [];
    }

    /**
     * Get member actions in members list
     *
     * @param Adherent $member Member
     *
     * @return array<int, string|array<string,mixed>>
     */
    public function getListActions(Adherent $member): array
    {
        return [];
    }

    /**
     * Get member actions on member card, shown to staff only: borrowings, for staff lending objects
     *
     * Members reach their own from the dashboard and the menu.
     *
     * @param Adherent $member Member
     *
     * @return array<int, string|array<string,mixed>>
     */
    public function getDetailedActions(Adherent $member): array
    {
        if ($member->id === null || !$this->accessControl->can('objectslend:lend')) {
            return [];
        }
        return [
            [
                'label' => _T("Borrowed objects", "objectslend"),
                'route' => $this->borrowingsRoute((int)$member->id),
                'icon' => 'briefcase grey'
            ]
        ];
    }

    /**
     * Get member batch actions
     *
     * @return array<int, string|array<string,mixed>>
     */
    public function getBatchActions(): array
    {
        return [];
    }

    /**
     * Get the preferences the plugin declares
     *
     * @return array<string, array<string, mixed>>
     */
    public function getPreferences(): array
    {
        return LendPreferences::getSchema();
    }

    /**
     * Extra public menus entries
     *
     * @return array<int, string|array<string,mixed>>
     */
    public function getPublicMenus(): array
    {
        return [];
    }

    /**
     * Is the plugin fully installed (including database, extra configuration, etc.)?
     */
    public function isInstalled(): bool
    {
        return
            $this->zdb->tableExists(LEND_PREFIX . LendCategory::TABLE)
                && $this->zdb->tableExists(LEND_PREFIX . LendObject::TABLE)
                && $this->zdb->tableExists(LEND_PREFIX . LendRent::TABLE)
        ;
    }

    /**
     * Database version of tables installed before versions tracking
     *
     * Parameters table has been dropped in 1.1, when preferences moved to core;
     * pictures tables in 1.2, when pictures were stored on disk only; objects
     * available count in 1.3; statuses in 1.4, when they were split into
     * locations, maintenance and borrow durations.
     */
    public function getLegacyDbVersion(): ?float
    {
        if ($this->zdb->tableExists(LEND_PREFIX . 'parameters')) {
            return 1.0;
        }
        if ($this->zdb->tableExists(LEND_PREFIX . 'pictures')) {
            return 1.1;
        }
        if (!$this->zdb->tableExists(LEND_PREFIX . LendObject::TABLE)) {
            return null;
        }
        foreach ($this->zdb->getColumns(LEND_PREFIX . LendObject::TABLE) as $column) {
            if ($column->getName() === 'nb_available') {
                return 1.2;
            }
        }
        if ($this->zdb->tableExists(LEND_PREFIX . 'status')) {
            return 1.3;
        }
        return null;
    }

    /**
     * Get default emails texts
     *
     * @return list<array{tref: string, tsubject: string, tbody: string, tcomment: string}>
     */
    public function getTexts(): array
    {
        return Notifier::getTexts();
    }

    /**
     * Get patterns emails texts may use
     *
     * @return array<string, array{title: string, pattern: string}>
     */
    public function getTextsPatterns(): array
    {
        return Notifier::getPatterns();
    }

    /**
     * Get console commands
     *
     * @return list<class-string<\Galette\Console\Command\AbstractCommand>>
     */
    public function getConsoleCommands(): array
    {
        return [Console\Reminders::class];
    }

    /**
     * Get scheduled tasks, run by the cron command of Galette
     *
     * @return list<class-string<\Galette\Core\ScheduledTasks\ScheduledTaskInterface>>
     */
    public function getScheduledTasks(): array
    {
        return [ScheduledTasks\RemindersTask::class];
    }
}
