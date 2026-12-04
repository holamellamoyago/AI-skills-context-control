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

use GlpiPlugin\Skillsync\CronTask as SkillsyncCronTask;
use GlpiPlugin\Skillsync\Profile;

/**
 * Install plugin database tables and register profile rights.
 *
 * @param array<string, mixed> $params
 * @return bool
 */
function plugin_skillsync_install(array $params = []): bool
{
    global $DB;

    $migration = new Migration(PLUGIN_SKILLSYNC_VERSION);

    $defaultCharset   = DBConnection::getDefaultCharset();
    $defaultCollation = DBConnection::getDefaultCollation();
    $defaultSign      = DBConnection::getDefaultPrimaryKeySignOption();

    if (!$DB->tableExists('glpi_plugin_skillsync_repositories')) {
        $query = "CREATE TABLE `glpi_plugin_skillsync_repositories` (
            `id` int {$defaultSign} NOT NULL AUTO_INCREMENT,
            `entities_id` int {$defaultSign} NOT NULL DEFAULT '0',
            `is_recursive` tinyint NOT NULL DEFAULT '0',
            `name` varchar(255) NOT NULL DEFAULT '',
            `url` varchar(512) NOT NULL DEFAULT '',
            `branch` varchar(255) NOT NULL DEFAULT 'main',
            `auth_type` varchar(32) NOT NULL DEFAULT 'none',
            `auth_secret` text DEFAULT NULL,
            `is_active` tinyint NOT NULL DEFAULT '1',
            `last_sync_at` timestamp NULL DEFAULT NULL,
            `last_commit` varchar(40) DEFAULT NULL,
            `last_error` text DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            `is_deleted` tinyint NOT NULL DEFAULT '0',
            PRIMARY KEY (`id`),
            KEY `entities_id` (`entities_id`),
            KEY `is_active` (`is_active`),
            KEY `is_deleted` (`is_deleted`)
        ) ENGINE=InnoDB DEFAULT CHARSET={$defaultCharset} COLLATE={$defaultCollation} ROW_FORMAT=DYNAMIC;";
        $DB->doQuery($query);
    }

    if (!$DB->tableExists('glpi_plugin_skillsync_skills')) {
        $query = "CREATE TABLE `glpi_plugin_skillsync_skills` (
            `id` int {$defaultSign} NOT NULL AUTO_INCREMENT,
            `plugin_skillsync_repositories_id` int {$defaultSign} NOT NULL DEFAULT '0',
            `entities_id` int {$defaultSign} NOT NULL DEFAULT '0',
            `is_recursive` tinyint NOT NULL DEFAULT '0',
            `name` varchar(255) NOT NULL DEFAULT '',
            `slug` varchar(255) NOT NULL DEFAULT '',
            `path` varchar(512) NOT NULL DEFAULT '',
            `description` text DEFAULT NULL,
            `is_active` tinyint NOT NULL DEFAULT '1',
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            `is_deleted` tinyint NOT NULL DEFAULT '0',
            PRIMARY KEY (`id`),
            UNIQUE KEY `unicity_repo_path` (`plugin_skillsync_repositories_id`, `path`),
            KEY `entities_id` (`entities_id`),
            KEY `slug` (`slug`),
            KEY `is_active` (`is_active`),
            KEY `is_deleted` (`is_deleted`)
        ) ENGINE=InnoDB DEFAULT CHARSET={$defaultCharset} COLLATE={$defaultCollation} ROW_FORMAT=DYNAMIC;";
        $DB->doQuery($query);
    }

    if (!$DB->tableExists('glpi_plugin_skillsync_skillversions')) {
        $query = "CREATE TABLE `glpi_plugin_skillsync_skillversions` (
            `id` int {$defaultSign} NOT NULL AUTO_INCREMENT,
            `plugin_skillsync_skills_id` int {$defaultSign} NOT NULL DEFAULT '0',
            `commit_hash` varchar(40) NOT NULL DEFAULT '',
            `version_label` varchar(64) DEFAULT NULL,
            `content_hash` char(64) NOT NULL DEFAULT '',
            `status` varchar(32) NOT NULL DEFAULT 'pending',
            `users_id_approver` int {$defaultSign} NOT NULL DEFAULT '0',
            `approved_at` timestamp NULL DEFAULT NULL,
            `approval_comment` text DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `unicity_skill_commit_hash` (`plugin_skillsync_skills_id`, `commit_hash`, `content_hash`),
            KEY `status` (`status`),
            KEY `approved_at` (`approved_at`),
            KEY `users_id_approver` (`users_id_approver`)
        ) ENGINE=InnoDB DEFAULT CHARSET={$defaultCharset} COLLATE={$defaultCollation} ROW_FORMAT=DYNAMIC;";
        $DB->doQuery($query);
    }

    if (!$DB->tableExists('glpi_plugin_skillsync_assignments')) {
        $query = "CREATE TABLE `glpi_plugin_skillsync_assignments` (
            `id` int {$defaultSign} NOT NULL AUTO_INCREMENT,
            `plugin_skillsync_skills_id` int {$defaultSign} NOT NULL DEFAULT '0',
            `profiles_id` int {$defaultSign} NOT NULL DEFAULT '0',
            `groups_id` int {$defaultSign} NOT NULL DEFAULT '0',
            `entities_id` int {$defaultSign} NOT NULL DEFAULT '0',
            `is_recursive` tinyint NOT NULL DEFAULT '0',
            `is_mandatory` tinyint NOT NULL DEFAULT '0',
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `unicity_assignment` (`plugin_skillsync_skills_id`, `profiles_id`, `groups_id`, `entities_id`, `is_recursive`),
            KEY `profiles_id` (`profiles_id`),
            KEY `groups_id` (`groups_id`),
            KEY `entities_id` (`entities_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET={$defaultCharset} COLLATE={$defaultCollation} ROW_FORMAT=DYNAMIC;";
        $DB->doQuery($query);
    }

    if (!$DB->tableExists('glpi_plugin_skillsync_installs')) {
        $query = "CREATE TABLE `glpi_plugin_skillsync_installs` (
            `id` int {$defaultSign} NOT NULL AUTO_INCREMENT,
            `users_id` int {$defaultSign} NOT NULL DEFAULT '0',
            `plugin_skillsync_skills_id` int {$defaultSign} NOT NULL DEFAULT '0',
            `plugin_skillsync_skillversions_id` int {$defaultSign} NOT NULL DEFAULT '0',
            `commit_hash` varchar(40) NOT NULL DEFAULT '',
            `content_hash` char(64) NOT NULL DEFAULT '',
            `source` varchar(32) NOT NULL DEFAULT 'cli',
            `installed_at` timestamp NULL DEFAULT NULL,
            `last_seen_at` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `unicity_user_skill` (`users_id`, `plugin_skillsync_skills_id`),
            KEY `plugin_skillsync_skillversions_id` (`plugin_skillsync_skillversions_id`),
            KEY `installed_at` (`installed_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET={$defaultCharset} COLLATE={$defaultCollation} ROW_FORMAT=DYNAMIC;";
        $DB->doQuery($query);
    }

    $migration->executeMigration();

    Profile::initProfile();
    Profile::createFirstAccess();

    CronTask::register(
        SkillsyncCronTask::class,
        SkillsyncCronTask::TASK_SCAN_REPOSITORIES,
        HOUR_TIMESTAMP,
        [
            'comment' => __('Scan configured Git repositories for skill updates', 'skillsync'),
        ]
    );

    return true;
}

/**
 * Uninstall plugin database tables and remove profile rights.
 *
 * @return bool
 */
function plugin_skillsync_uninstall(): bool
{
    global $DB;

    $tables = [
        'glpi_plugin_skillsync_installs',
        'glpi_plugin_skillsync_assignments',
        'glpi_plugin_skillsync_skillversions',
        'glpi_plugin_skillsync_skills',
        'glpi_plugin_skillsync_repositories',
    ];

    foreach ($tables as $table) {
        $DB->doQuery("DROP TABLE IF EXISTS `{$table}`;");
    }

    Profile::removeRightsFromSession();
    ProfileRight::deleteProfileRights(Profile::getAllRightNames());

    return true;
}
