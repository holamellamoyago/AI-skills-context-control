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

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Skillsync\Assignment;
use GlpiPlugin\Skillsync\GitReader;
use GlpiPlugin\Skillsync\Menu;
use GlpiPlugin\Skillsync\Profile;
use GlpiPlugin\Skillsync\Repository;
use GlpiPlugin\Skillsync\SkillVersion;

Session::checkLoginUser();

global $CFG_GLPI, $DB;

$pageUrl    = ($CFG_GLPI['root_doc'] ?? '') . '/plugins/skillsync/front/myskills.php';
$canRefresh = Session::haveRight(Profile::RIGHT_SKILL, UPDATE);

if (isset($_POST['refresh_repos'])) {
    Session::checkRight(Profile::RIGHT_SKILL, UPDATE);

    $iterator = $DB->request([
        'SELECT' => ['id'],
        'FROM'   => Repository::getTable(),
        'WHERE'  => [
            'is_active'  => 1,
            'is_deleted' => 0,
        ],
        'ORDER'  => ['id ASC'],
    ]);

    $totalRepos      = 0;
    $succeededRepos  = 0;
    $versionsCreated = 0;
    $errors          = [];

    foreach ($iterator as $row) {
        $repo = new Repository();
        if (!$repo->getFromDB((int) $row['id'])) {
            continue;
        }

        $totalRepos++;
        $result = GitReader::syncRepository($repo);
        if ($result['success']) {
            $succeededRepos++;
            $versionsCreated += $result['versions_created'];
        } else {
            $errors[] = sprintf(
                '%s: %s',
                (string) ($repo->fields['name'] ?? ('#' . $repo->getID())),
                (string) ($result['error'] ?? __('Unknown error', 'skillsync'))
            );
        }
    }

    if ($totalRepos === 0) {
        Session::addMessageAfterRedirect(
            __('No active repositories configured to scan.', 'skillsync'),
            false,
            WARNING
        );
    } elseif ($errors === []) {
        Session::addMessageAfterRedirect(
            sprintf(
                __('Scanned %1$d repository(ies); %2$d new pending version(s) created.', 'skillsync'),
                $succeededRepos,
                $versionsCreated
            ),
            false,
            INFO
        );
    } else {
        Session::addMessageAfterRedirect(
            sprintf(
                __('Scanned %1$d/%2$d repository(ies); %3$d new pending version(s) created. Errors: %4$s', 'skillsync'),
                $succeededRepos,
                $totalRepos,
                $versionsCreated,
                implode(' | ', $errors)
            ),
            false,
            $succeededRepos > 0 ? WARNING : ERROR
        );
    }

    Html::redirect($pageUrl);
}

$userId         = (int) Session::getLoginUserID();
$resolvedSkills = Assignment::resolveSkillsForUser($userId);

$installsTable = 'glpi_plugin_skillsync_installs';
$versionsTable = SkillVersion::getTable();

$installedBySkill = [];
$installIterator  = $DB->request([
    'SELECT' => [
        "{$installsTable}.plugin_skillsync_skills_id",
        "{$installsTable}.plugin_skillsync_skillversions_id",
        "{$installsTable}.commit_hash",
        "{$installsTable}.content_hash",
        "{$installsTable}.last_seen_at",
        "{$versionsTable}.version_label",
    ],
    'FROM'      => $installsTable,
    'LEFT JOIN' => [
        $versionsTable => [
            'ON' => [
                $installsTable => 'plugin_skillsync_skillversions_id',
                $versionsTable => 'id',
            ],
        ],
    ],
    'WHERE' => [
        "{$installsTable}.users_id" => $userId,
    ],
]);

foreach ($installIterator as $row) {
    $installedBySkill[(int) $row['plugin_skillsync_skills_id']] = $row;
}

$skillsView = [];
foreach ($resolvedSkills as $skill) {
    $skillId     = (int) $skill['id'];
    $availVer    = $skill['version'];
    $availVerId  = (int) $availVer['id'];
    $availLabel  = trim((string) ($availVer['label'] ?? ''));
    $availCommit = (string) ($availVer['commit_hash'] ?? '');
    $availHash   = (string) ($availVer['content_hash'] ?? '');
    $approvedAt  = (string) ($availVer['approved_at'] ?? '');

    $installed = $installedBySkill[$skillId] ?? null;
    $instView  = null;
    $status    = 'not_installed';

    if ($installed !== null) {
        $instVerId  = (int) ($installed['plugin_skillsync_skillversions_id'] ?? 0);
        $instLabel  = trim((string) ($installed['version_label'] ?? ''));
        $instCommit = (string) ($installed['commit_hash'] ?? '');
        $instHash   = (string) ($installed['content_hash'] ?? '');
        $lastSeen   = (string) ($installed['last_seen_at'] ?? '');

        $instView = [
            'version_id'      => $instVerId,
            'display_version' => $instLabel !== '' ? $instLabel : ('#' . $instVerId),
            'short_commit'    => $instCommit !== '' ? substr($instCommit, 0, 7) : '',
            'last_seen_at'    => $lastSeen !== '' ? Html::convDateTime($lastSeen) : '',
        ];

        $status = ($instVerId === $availVerId && $instHash === $availHash)
            ? 'up_to_date'
            : 'update_available';
    }

    $skillsView[] = [
        'id'          => $skillId,
        'name'        => (string) $skill['name'],
        'slug'        => (string) $skill['slug'],
        'description' => (string) ($skill['description'] ?? ''),
        'mandatory'   => (bool) $skill['mandatory'],
        'installed'   => $instView,
        'available'   => [
            'version_id'      => $availVerId,
            'display_version' => $availLabel !== '' ? $availLabel : ('#' . $availVerId),
            'short_commit'    => $availCommit !== '' ? substr($availCommit, 0, 7) : '',
            'approved_at'     => $approvedAt !== '' ? Html::convDateTime($approvedAt) : '',
        ],
        'sync_status' => $status,
    ];
}

$baseUrl = rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/');

Html::header(
    __('My skills', 'skillsync'),
    '',
    'tools',
    Menu::class,
    'myskills'
);

TemplateRenderer::getInstance()->display('@skillsync/myskills.html.twig', [
    'title'         => __('My skills', 'skillsync'),
    'skills'        => $skillsView,
    'can_refresh'   => $canRefresh,
    'form_action'   => $pageUrl,
    'sync_command'  => 'skillsync sync',
    'login_command' => sprintf('skillsync login --url %s --token <API_TOKEN>', $baseUrl !== '' ? $baseUrl : 'http://localhost:10012'),
]);

Html::footer();
