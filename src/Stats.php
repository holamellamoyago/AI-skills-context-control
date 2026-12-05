<?php

/**
 * -------------------------------------------------------------------------
 * Skill Sync plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * LICENSE
 *
 * This file is part of Skill Sync.
 *
 * Skill Sync is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * Skill Sync is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with Skill Sync. If not, see <http://www.gnu.org/licenses/>.
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Skillsync;

use DBConnection;
use Glpi\DBAL\QueryExpression;
use Group;
use Group_User;
use Session;
use User;

/**
 * Usage statistics and GLPI 12 dashboard card providers for Skill Sync.
 *
 * Only aggregated metadata (skill, version, date, user/group counts) is
 * queried and exposed; session content is never recorded or displayed.
 */
class Stats
{
    public const TABLE_INSTALLS = 'glpi_plugin_skillsync_installs';

    private const CHART_WIDGETS = [
        'pie',
        'donut',
        'halfpie',
        'halfdonut',
        'bar',
        'hbar',
        'multipleNumber',
        'summaryNumbers',
    ];

    /**
     * Register Skill Sync cards into GLPI's dashboard card registry.
     *
     * @param array<string, array<string, mixed>>|null $cards
     * @return array<string, array<string, mixed>>
     */
    public static function getDashboardCards(?array $cards = null): array
    {
        $cards = $cards ?? [];

        if (!Session::haveRight(Profile::RIGHT_SKILL, READ)) {
            return $cards;
        }

        $group = __('Skill Sync', 'skillsync');

        $cards['plugin_skillsync_total_installs'] = [
            'widgettype' => ['bigNumber'],
            'itemtype'   => Skill::class,
            'group'      => $group,
            'label'      => __('Total skill installations', 'skillsync'),
            'provider'   => self::class . '::getTotalInstallsCount',
        ];

        $cards['plugin_skillsync_active_users'] = [
            'widgettype' => ['bigNumber'],
            'itemtype'   => Skill::class,
            'group'      => $group,
            'label'      => __('Active Skill Sync users', 'skillsync'),
            'provider'   => self::class . '::getActiveUsersCount',
        ];

        $cards['plugin_skillsync_installs_by_skill'] = [
            'widgettype' => self::CHART_WIDGETS,
            'itemtype'   => Skill::class,
            'group'      => $group,
            'label'      => __('Skill installations by skill', 'skillsync'),
            'provider'   => self::class . '::getInstallsBySkill',
        ];

        $cards['plugin_skillsync_installs_by_group'] = [
            'widgettype' => self::CHART_WIDGETS,
            'itemtype'   => Skill::class,
            'group'      => $group,
            'label'      => __('Skill installations by group', 'skillsync'),
            'provider'   => self::class . '::getInstallsByGroup',
        ];

        $cards['plugin_skillsync_installs_by_version'] = [
            'widgettype' => self::CHART_WIDGETS,
            'itemtype'   => Skill::class,
            'group'      => $group,
            'label'      => __('Skill installations by version', 'skillsync'),
            'provider'   => self::class . '::getInstallsByVersion',
        ];

        return $cards;
    }

    /**
     * Register a default Skill Sync usage dashboard configuration.
     *
     * @param array<int, array<string, mixed>>|null $dashboards
     * @return array<int, array<string, mixed>>
     */
    public static function getDefaultDashboards(?array $dashboards = null): array
    {
        $dashboards = $dashboards ?? [];

        $dashboards[] = [
            'key'     => 'plugin_skillsync_usage',
            'name'    => __('Skill Sync usage', 'skillsync'),
            'context' => 'core',
            'items'   => [
                [
                    'x'            => 0,
                    'y'            => 0,
                    'width'        => 3,
                    'height'       => 2,
                    'gridstack_id' => 'plugin_skillsync_total_installs_1',
                    'card_id'      => 'plugin_skillsync_total_installs',
                    'card_options' => [
                        'color'      => '#3b82f6',
                        'widgettype' => 'bigNumber',
                    ],
                ],
                [
                    'x'            => 3,
                    'y'            => 0,
                    'width'        => 3,
                    'height'       => 2,
                    'gridstack_id' => 'plugin_skillsync_active_users_1',
                    'card_id'      => 'plugin_skillsync_active_users',
                    'card_options' => [
                        'color'      => '#10b981',
                        'widgettype' => 'bigNumber',
                    ],
                ],
                [
                    'x'            => 0,
                    'y'            => 2,
                    'width'        => 6,
                    'height'       => 4,
                    'gridstack_id' => 'plugin_skillsync_installs_by_skill_1',
                    'card_id'      => 'plugin_skillsync_installs_by_skill',
                    'card_options' => [
                        'palette'      => 'tab10',
                        'widgettype'   => 'hbar',
                        'use_gradient' => '0',
                        'limit'        => '10',
                    ],
                ],
                [
                    'x'            => 6,
                    'y'            => 0,
                    'width'        => 6,
                    'height'       => 3,
                    'gridstack_id' => 'plugin_skillsync_installs_by_group_1',
                    'card_id'      => 'plugin_skillsync_installs_by_group',
                    'card_options' => [
                        'palette'      => 'tab10',
                        'widgettype'   => 'donut',
                        'use_gradient' => '0',
                        'limit'        => '10',
                    ],
                ],
                [
                    'x'            => 6,
                    'y'            => 3,
                    'width'        => 6,
                    'height'       => 3,
                    'gridstack_id' => 'plugin_skillsync_installs_by_version_1',
                    'card_id'      => 'plugin_skillsync_installs_by_version',
                    'card_options' => [
                        'palette'      => 'tab10',
                        'widgettype'   => 'pie',
                        'use_gradient' => '0',
                        'limit'        => '10',
                    ],
                ],
            ],
        ];

        return $dashboards;
    }

    /**
     * Count total recorded skill installations across active users and non-deleted skills.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function getTotalInstallsCount(array $params = []): array
    {
        $label = (string) ($params['label'] ?? __('Total skill installations', 'skillsync'));

        if (!Session::haveRight(Profile::RIGHT_SKILL, READ)) {
            return self::emptyBigNumber($label, Skill::getIcon());
        }

        $DB         = DBConnection::getReadConnection();
        $skillTable = Skill::getTable();
        $userTable  = User::getTable();

        $row = $DB->request([
            'COUNT'      => 'cpt',
            'FROM'       => self::TABLE_INSTALLS,
            'INNER JOIN' => [
                $skillTable => [
                    'ON' => [
                        $skillTable          => 'id',
                        self::TABLE_INSTALLS => 'plugin_skillsync_skills_id',
                    ],
                ],
                $userTable => [
                    'ON' => [
                        $userTable           => 'id',
                        self::TABLE_INSTALLS => 'users_id',
                    ],
                ],
            ],
            'WHERE' => self::baseWhere($skillTable, $userTable),
        ])->current();

        return [
            'number' => (int) ($row['cpt'] ?? 0),
            'url'    => Skill::getSearchURL(),
            'label'  => $label,
            'icon'   => Skill::getIcon(),
        ];
    }

    /**
     * Count distinct active users who have synced at least one skill.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function getActiveUsersCount(array $params = []): array
    {
        $label = (string) ($params['label'] ?? __('Active Skill Sync users', 'skillsync'));

        if (!Session::haveRight(Profile::RIGHT_SKILL, READ)) {
            return self::emptyBigNumber($label, 'ti ti-users');
        }

        $DB         = DBConnection::getReadConnection();
        $skillTable = Skill::getTable();
        $userTable  = User::getTable();

        $row = $DB->request([
            'SELECT'     => [
                'COUNT DISTINCT' => self::TABLE_INSTALLS . '.users_id AS cpt',
            ],
            'FROM'       => self::TABLE_INSTALLS,
            'INNER JOIN' => [
                $skillTable => [
                    'ON' => [
                        $skillTable          => 'id',
                        self::TABLE_INSTALLS => 'plugin_skillsync_skills_id',
                    ],
                ],
                $userTable => [
                    'ON' => [
                        $userTable           => 'id',
                        self::TABLE_INSTALLS => 'users_id',
                    ],
                ],
            ],
            'WHERE' => self::baseWhere($skillTable, $userTable),
        ])->current();

        return [
            'number' => (int) ($row['cpt'] ?? 0),
            'url'    => Skill::getSearchURL(),
            'label'  => $label,
            'icon'   => 'ti ti-users',
        ];
    }

    /**
     * Return installation counts grouped by skill.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function getInstallsBySkill(array $params = []): array
    {
        $label = (string) ($params['label'] ?? __('Skill installations by skill', 'skillsync'));

        if (!Session::haveRight(Profile::RIGHT_SKILL, READ)) {
            return self::emptySeries($label, Skill::getIcon());
        }

        $DB         = DBConnection::getReadConnection();
        $skillTable = Skill::getTable();
        $userTable  = User::getTable();
        $limit      = self::resolveLimit($params);

        $iterator = $DB->request([
            'SELECT'     => [
                "$skillTable.id AS skill_id",
                "$skillTable.name AS skill_name",
                "$skillTable.slug AS skill_slug",
                'COUNT' => self::TABLE_INSTALLS . '.id AS cpt',
            ],
            'FROM'       => self::TABLE_INSTALLS,
            'INNER JOIN' => [
                $skillTable => [
                    'ON' => [
                        $skillTable          => 'id',
                        self::TABLE_INSTALLS => 'plugin_skillsync_skills_id',
                    ],
                ],
                $userTable => [
                    'ON' => [
                        $userTable           => 'id',
                        self::TABLE_INSTALLS => 'users_id',
                    ],
                ],
            ],
            'WHERE'   => self::baseWhere($skillTable, $userTable),
            'GROUPBY' => "$skillTable.id",
            'ORDERBY' => 'cpt DESC',
            'LIMIT'   => $limit,
        ]);

        $data = [];
        foreach ($iterator as $row) {
            $skillId   = (int) $row['skill_id'];
            $skillName = trim((string) ($row['skill_name'] ?? ''));
            if ($skillName === '') {
                $skillName = (string) ($row['skill_slug'] ?? ('#' . $skillId));
            }

            $data[] = [
                'number' => (int) $row['cpt'],
                'label'  => $skillName,
                'url'    => Skill::getFormURLWithID($skillId),
            ];
        }

        return [
            'data'  => $data !== [] ? $data : ['nodata' => true],
            'label' => $label,
            'icon'  => Skill::getIcon(),
        ];
    }

    /**
     * Return installation counts grouped by user group.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function getInstallsByGroup(array $params = []): array
    {
        $label = (string) ($params['label'] ?? __('Skill installations by group', 'skillsync'));

        if (!Session::haveRight(Profile::RIGHT_SKILL, READ)) {
            return self::emptySeries($label, Group::getIcon());
        }

        $DB             = DBConnection::getReadConnection();
        $skillTable     = Skill::getTable();
        $userTable      = User::getTable();
        $groupTable     = Group::getTable();
        $groupUserTable = Group_User::getTable();
        $limit          = self::resolveLimit($params);

        $iterator = $DB->request([
            'SELECT'     => [
                new QueryExpression("COALESCE(`{$groupTable}`.`id`, 0) AS `group_id`"),
                "$groupTable.name AS group_name",
                'COUNT' => self::TABLE_INSTALLS . '.id AS cpt',
            ],
            'FROM'       => self::TABLE_INSTALLS,
            'INNER JOIN' => [
                $skillTable => [
                    'ON' => [
                        $skillTable          => 'id',
                        self::TABLE_INSTALLS => 'plugin_skillsync_skills_id',
                    ],
                ],
                $userTable => [
                    'ON' => [
                        $userTable           => 'id',
                        self::TABLE_INSTALLS => 'users_id',
                    ],
                ],
            ],
            'LEFT JOIN'  => [
                $groupUserTable => [
                    'ON' => [
                        $groupUserTable      => 'users_id',
                        self::TABLE_INSTALLS => 'users_id',
                    ],
                ],
                $groupTable => [
                    'ON' => [
                        $groupTable     => 'id',
                        $groupUserTable => 'groups_id',
                    ],
                ],
            ],
            'WHERE'   => self::baseWhere($skillTable, $userTable),
            'GROUPBY' => [
                new QueryExpression("COALESCE(`{$groupTable}`.`id`, 0)"),
                "$groupTable.name",
            ],
            'ORDERBY' => 'cpt DESC',
            'LIMIT'   => $limit,
        ]);

        $data = [];
        foreach ($iterator as $row) {
            $groupId   = (int) ($row['group_id'] ?? 0);
            $groupName = trim((string) ($row['group_name'] ?? ''));

            $entry = [
                'number' => (int) $row['cpt'],
                'label'  => $groupName !== '' ? $groupName : __('No group', 'skillsync'),
            ];
            if ($groupId > 0) {
                $entry['url'] = Group::getFormURLWithID($groupId);
            }

            $data[] = $entry;
        }

        return [
            'data'  => $data !== [] ? $data : ['nodata' => true],
            'label' => $label,
            'icon'  => Group::getIcon(),
        ];
    }

    /**
     * Return installation counts grouped by skill and installed version.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function getInstallsByVersion(array $params = []): array
    {
        $label = (string) ($params['label'] ?? __('Skill installations by version', 'skillsync'));

        if (!Session::haveRight(Profile::RIGHT_SKILL, READ)) {
            return self::emptySeries($label, SkillVersion::getIcon());
        }

        $DB           = DBConnection::getReadConnection();
        $skillTable   = Skill::getTable();
        $versionTable = SkillVersion::getTable();
        $userTable    = User::getTable();
        $limit        = self::resolveLimit($params);

        $iterator = $DB->request([
            'SELECT'     => [
                "$skillTable.id AS skill_id",
                "$skillTable.name AS skill_name",
                "$versionTable.id AS version_id",
                "$versionTable.version_label AS version_label",
                self::TABLE_INSTALLS . '.commit_hash AS commit_hash',
                'COUNT' => self::TABLE_INSTALLS . '.id AS cpt',
            ],
            'FROM'       => self::TABLE_INSTALLS,
            'INNER JOIN' => [
                $skillTable => [
                    'ON' => [
                        $skillTable          => 'id',
                        self::TABLE_INSTALLS => 'plugin_skillsync_skills_id',
                    ],
                ],
                $userTable => [
                    'ON' => [
                        $userTable           => 'id',
                        self::TABLE_INSTALLS => 'users_id',
                    ],
                ],
            ],
            'LEFT JOIN' => [
                $versionTable => [
                    'ON' => [
                        $versionTable        => 'id',
                        self::TABLE_INSTALLS => 'plugin_skillsync_skillversions_id',
                    ],
                ],
            ],
            'WHERE'   => self::baseWhere($skillTable, $userTable),
            'GROUPBY' => [
                "$skillTable.id",
                "$versionTable.id",
                self::TABLE_INSTALLS . '.commit_hash',
            ],
            'ORDERBY' => 'cpt DESC',
            'LIMIT'   => $limit,
        ]);

        $data = [];
        foreach ($iterator as $row) {
            $skillId      = (int) $row['skill_id'];
            $skillName    = trim((string) ($row['skill_name'] ?? ''));
            $versionLabel = trim((string) ($row['version_label'] ?? ''));
            $commitShort  = substr((string) ($row['commit_hash'] ?? ''), 0, 7);
            $versionText  = $versionLabel !== '' ? $versionLabel : ($commitShort !== '' ? $commitShort : '?');

            $data[] = [
                'number' => (int) $row['cpt'],
                'label'  => sprintf('%s (%s)', $skillName !== '' ? $skillName : ('#' . $skillId), $versionText),
                'url'    => Skill::getFormURLWithID($skillId),
            ];
        }

        return [
            'data'  => $data !== [] ? $data : ['nodata' => true],
            'label' => $label,
            'icon'  => SkillVersion::getIcon(),
        ];
    }

    /**
     * Build common entity and active-record WHERE criteria for statistics queries.
     *
     * @return array<string, mixed>
     */
    private static function baseWhere(string $skillTable, string $userTable): array
    {
        return [
            "$skillTable.is_deleted" => 0,
            "$userTable.is_deleted"  => 0,
            "$userTable.is_active"   => 1,
        ] + getEntitiesRestrictCriteria($skillTable, '', '', true);
    }

    /**
     * Resolve positive row limit for chart widgets.
     *
     * @param array<string, mixed> $params
     */
    private static function resolveLimit(array $params): int
    {
        $limit = (int) ($params['limit'] ?? 15);
        return $limit > 0 ? $limit : 15;
    }

    /**
     * @return array<string, mixed>
     */
    private static function emptyBigNumber(string $label, string $icon): array
    {
        return [
            'number' => 0,
            'label'  => $label,
            'icon'   => $icon,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function emptySeries(string $label, string $icon): array
    {
        return [
            'data'  => ['nodata' => true],
            'label' => $label,
            'icon'  => $icon,
        ];
    }
}
