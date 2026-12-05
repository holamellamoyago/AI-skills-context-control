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

use Glpi\Plugin\Hooks;
use GlpiPlugin\Skillsync\Assignment;
use GlpiPlugin\Skillsync\CronTask as SkillsyncCronTask;
use GlpiPlugin\Skillsync\Menu;
use GlpiPlugin\Skillsync\Profile;
use GlpiPlugin\Skillsync\Repository;
use GlpiPlugin\Skillsync\Skill;
use GlpiPlugin\Skillsync\SkillVersion;
use GlpiPlugin\Skillsync\Stats;

define('PLUGIN_SKILLSYNC_VERSION', '0.1.0');
define('PLUGIN_SKILLSYNC_MIN_GLPI', '12.0.0');
define('PLUGIN_SKILLSYNC_MAX_GLPI', '12.99.99');

/**
 * Initialize plugin hooks, classes, and menu entries.
 *
 * @return void
 */
function plugin_init_skillsync(): void
{
    global $PLUGIN_HOOKS;

    $PLUGIN_HOOKS['csrf_compliant']['skillsync'] = true;

    $PLUGIN_HOOKS[Hooks::SECURED_FIELDS]['skillsync'] = [
        'glpi_plugin_skillsync_repositories.auth_secret',
    ];

    Plugin::registerClass(Profile::class, ['addtabon' => \Profile::class]);
    Plugin::registerClass(Repository::class);
    Plugin::registerClass(Skill::class);
    Plugin::registerClass(SkillVersion::class, ['addtabon' => Skill::class]);
    Plugin::registerClass(Assignment::class, ['addtabon' => Skill::class]);
    Plugin::registerClass(SkillsyncCronTask::class);

    $PLUGIN_HOOKS[Hooks::DASHBOARD_CARDS]['skillsync']    = [Stats::class, 'getDashboardCards'];
    $PLUGIN_HOOKS[Hooks::DASHBOARD_DEFAULTS]['skillsync'] = [Stats::class, 'getDefaultDashboards'];

    if (Session::getLoginUserID()) {
        $PLUGIN_HOOKS[Hooks::MENU_TOADD]['skillsync'] = [
            'tools' => Menu::class,
        ];
    }
}

/**
 * Return plugin metadata and version requirements.
 *
 * @return array<string, mixed>
 */
function plugin_version_skillsync(): array
{
    return [
        'name'         => __('Skill Sync', 'skillsync'),
        'version'      => PLUGIN_SKILLSYNC_VERSION,
        'author'       => 'Yago Otero',
        'license'      => 'GPLv2+',
        'homepage'     => 'https://github.com/YagoOtero/AI-skills-context-control',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_SKILLSYNC_MIN_GLPI,
                'max' => PLUGIN_SKILLSYNC_MAX_GLPI,
            ],
            'php' => [
                'min' => '8.2',
            ],
        ],
    ];
}

/**
 * Verify GLPI version prerequisites before enabling the plugin.
 *
 * @return bool
 */
function plugin_skillsync_check_prerequisites(): bool
{
    if (
        version_compare(GLPI_VERSION, PLUGIN_SKILLSYNC_MIN_GLPI, '<')
        || version_compare(GLPI_VERSION, PLUGIN_SKILLSYNC_MAX_GLPI, '>')
    ) {
        return false;
    }

    return true;
}

/**
 * Verify plugin configuration state.
 *
 * @param bool $verbose
 * @return bool
 */
function plugin_skillsync_check_config(bool $verbose = false): bool
{
    return true;
}
