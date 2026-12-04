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

use CommonDBTM;
use CommonGLPI;
use Dropdown;
use Entity;
use Group;
use Group_User;
use Html;
use Profile as GlpiProfile;
use Profile_User;
use Session;
use User;

/**
 * Skill assignment rules by profile, group, and entity (with recursive and mandatory flags),
 * plus P2 user skill resolution logic.
 */
class Assignment extends CommonDBTM
{
    public static string $rightname = Profile::RIGHT_ASSIGNMENT;
    public bool $dohistory = true;

    /**
     * @param int $nb
     * @return string
     */
    public static function getTypeName($nb = 0): string
    {
        return _n('Assignment', 'Assignments', $nb, 'skillsync');
    }

    /**
     * @return string
     */
    public static function getIcon(): string
    {
        return 'ti ti-users-group';
    }

    /**
     * @param CommonGLPI $item
     * @param int $withtemplate
     * @return string|array<int, string>
     */
    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if ($item instanceof Skill && static::canView()) {
            $nb = 0;
            if ($_SESSION['glpishow_count_on_tabs']) {
                $nb = countElementsInTable(
                    self::getTable(),
                    ['plugin_skillsync_skills_id' => (int) $item->getID()]
                );
            }

            return self::createTabEntry(self::getTypeName(Session::getPluralNumber()), $nb, $item::getType());
        }

        return '';
    }

    /**
     * @param CommonGLPI $item
     * @param int $tabnum
     * @param int $withtemplate
     * @return bool
     */
    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0): bool
    {
        if ($item instanceof Skill) {
            self::showForSkill($item);
        }

        return true;
    }

    /**
     * Validate and normalize assignment fields before inserting into DB.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|false
     */
    public function prepareInputForAdd($input)
    {
        $skillId     = (int) ($input['plugin_skillsync_skills_id'] ?? 0);
        $profilesId  = (int) ($input['profiles_id'] ?? 0);
        $groupsId    = (int) ($input['groups_id'] ?? 0);
        $entitiesId  = (int) ($input['entities_id'] ?? 0);
        $isRecursive = !empty($input['is_recursive']) ? 1 : 0;
        $isMandatory = !empty($input['is_mandatory']) ? 1 : 0;

        if ($skillId <= 0) {
            Session::addMessageAfterRedirect(__('Invalid skill.', 'skillsync'), false, ERROR);
            return false;
        }

        $skill = new Skill();
        if (!$skill->getFromDB($skillId)) {
            Session::addMessageAfterRedirect(__('Skill not found.', 'skillsync'), false, ERROR);
            return false;
        }

        $existing = countElementsInTable(self::getTable(), [
            'plugin_skillsync_skills_id' => $skillId,
            'profiles_id'                => $profilesId,
            'groups_id'                  => $groupsId,
            'entities_id'                => $entitiesId,
            'is_recursive'               => $isRecursive,
        ]);

        if ($existing > 0) {
            Session::addMessageAfterRedirect(
                __('An identical assignment already exists for this skill.', 'skillsync'),
                false,
                ERROR
            );
            return false;
        }

        $input['plugin_skillsync_skills_id'] = $skillId;
        $input['profiles_id']                = $profilesId;
        $input['groups_id']                  = $groupsId;
        $input['entities_id']                = $entitiesId;
        $input['is_recursive']               = $isRecursive;
        $input['is_mandatory']               = $isMandatory;

        return $input;
    }

    /**
     * Render the Authorizations-style assignment form and list inside a Skill's tab.
     *
     * @param Skill $skill
     * @return void
     */
    public static function showForSkill(Skill $skill): void
    {
        global $DB;

        $skillId = (int) $skill->getID();
        if (!$skill->can($skillId, READ) || !static::canView()) {
            return;
        }

        $canCreate = static::canCreate();
        $canPurge  = static::canPurge() || static::canDelete();

        if ($canCreate) {
            self::renderAddForm($skillId);
        }

        $iterator = $DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => ['plugin_skillsync_skills_id' => $skillId],
            'ORDER' => ['id DESC'],
        ]);

        echo "<div class='spaced'>";
        echo "<table class='tab_cadre_fixehov'>";
        echo "<tr>";
        echo "<th>" . Entity::getTypeName(1) . "</th>";
        echo "<th>" . GlpiProfile::getTypeName(1) . "</th>";
        echo "<th>" . Group::getTypeName(1) . "</th>";
        echo "<th>" . __('Type', 'skillsync') . "</th>";
        if ($canPurge) {
            echo "<th>" . __('Actions', 'skillsync') . "</th>";
        }
        echo "</tr>";

        if (count($iterator) === 0) {
            $colspan = $canPurge ? 5 : 4;
            echo "<tr class='tab_bg_1'><td colspan='{$colspan}' class='center'>"
                . __('No assignments found.', 'skillsync') . "</td></tr>";
        } else {
            $canViewEntity  = Entity::canView();
            $canViewProfile = GlpiProfile::canView();
            $canViewGroup   = Group::canView();

            foreach ($iterator as $row) {
                $assignId    = (int) $row['id'];
                $entitiesId  = (int) $row['entities_id'];
                $profilesId  = (int) $row['profiles_id'];
                $groupsId    = (int) $row['groups_id'];
                $isRecursive = (int) $row['is_recursive'] === 1;
                $isMandatory = (int) $row['is_mandatory'] === 1;

                // Entity formatting with (R) indicator matching Profile_User Authorizations
                $entityName = Dropdown::getDropdownName(Entity::getTable(), $entitiesId);
                $entityHtml = self::esc((string) $entityName);
                if ($canViewEntity) {
                    $entityHtml = "<a href='" . self::esc(Entity::getFormURLWithID($entitiesId)) . "'>"
                        . $entityHtml . "</a>";
                }
                if ($isRecursive) {
                    $entityHtml .= " <span class='fw-bold'>(" . __('R') . ")</span>";
                }

                // Profile formatting
                if ($profilesId === 0) {
                    $profileHtml = "<span class='text-muted'>" . __('All profiles', 'skillsync') . "</span>";
                } else {
                    $profileName = Dropdown::getDropdownName(GlpiProfile::getTable(), $profilesId);
                    $profileHtml = self::esc((string) $profileName);
                    if ($canViewProfile) {
                        $profileHtml = "<a href='" . self::esc(GlpiProfile::getFormURLWithID($profilesId)) . "'>"
                            . $profileHtml . "</a>";
                    }
                }

                // Group formatting
                if ($groupsId === 0) {
                    $groupHtml = "<span class='text-muted'>" . __('All groups', 'skillsync') . "</span>";
                } else {
                    $groupName = Dropdown::getDropdownName(Group::getTable(), $groupsId);
                    $groupHtml = self::esc((string) $groupName);
                    if ($canViewGroup) {
                        $groupHtml = "<a href='" . self::esc(Group::getFormURLWithID($groupsId)) . "'>"
                            . $groupHtml . "</a>";
                    }
                }

                // Mandatory / Optional badge
                if ($isMandatory) {
                    $typeBadge = "<span class='badge bg-danger text-white'>"
                        . __('Mandatory', 'skillsync') . "</span>";
                } else {
                    $typeBadge = "<span class='badge bg-secondary text-white'>"
                        . __('Optional', 'skillsync') . "</span>";
                }

                echo "<tr class='tab_bg_1'>";
                echo "<td>{$entityHtml}</td>";
                echo "<td>{$profileHtml}</td>";
                echo "<td>{$groupHtml}</td>";
                echo "<td>{$typeBadge}</td>";

                if ($canPurge) {
                    echo "<td>";
                    echo "<form method='post' action='" . self::esc(self::getFormURL()) . "' class='d-inline'>";
                    echo Html::hidden('id', ['value' => $assignId]);
                    echo "<button type='submit' name='purge' value='1' class='btn btn-sm btn-outline-danger' "
                        . "onclick=\"return confirm('" . self::esc(__('Delete this assignment?', 'skillsync')) . "');\">"
                        . "<i class='ti ti-trash me-1'></i>" . _x('button', 'Delete permanently')
                        . "</button>";
                    Html::closeForm();
                    echo "</td>";
                }

                echo "</tr>";
            }
        }

        echo "</table>";
        echo "</div>";
    }

    /**
     * Render the Authorizations-style form to add a new skill assignment.
     *
     * @param int $skillId
     * @return void
     */
    private static function renderAddForm(int $skillId): void
    {
        echo "<div class='card mb-3'>";
        echo "<form method='post' action='" . self::esc(self::getFormURL()) . "' data-submit-once>";
        echo Html::hidden('plugin_skillsync_skills_id', ['value' => $skillId]);

        echo "<div class='card-header'><h3 class='card-title'>"
            . __('Add an assignment', 'skillsync') . "</h3></div>";

        echo "<div class='card-body'>";
        echo "<div class='row g-3 align-items-end'>";

        // Entity
        echo "<div class='col-md-3'>";
        echo "<label class='form-label'>" . Entity::getTypeName(1) . "</label>";
        Entity::dropdown([
            'name'   => 'entities_id',
            'value'  => (int) ($_SESSION['glpiactive_entity'] ?? 0),
            'entity' => $_SESSION['glpiactiveentities'] ?? [],
        ]);
        echo "</div>";

        // Recursive
        echo "<div class='col-md-2'>";
        echo "<label class='form-label'>" . __('Recursive') . "</label>";
        Dropdown::showYesNo('is_recursive', 0);
        echo "</div>";

        // Profile
        echo "<div class='col-md-3'>";
        echo "<label class='form-label'>" . GlpiProfile::getTypeName(1) . "</label>";
        GlpiProfile::dropdown([
            'name'                => 'profiles_id',
            'value'               => 0,
            'display_emptychoice' => true,
            'emptylabel'          => __('All profiles', 'skillsync'),
        ]);
        echo "</div>";

        // Group
        echo "<div class='col-md-2'>";
        echo "<label class='form-label'>" . Group::getTypeName(1) . "</label>";
        Group::dropdown([
            'name'                => 'groups_id',
            'value'               => 0,
            'entity'              => $_SESSION['glpiactiveentities'] ?? [],
            'display_emptychoice' => true,
            'emptylabel'          => __('All groups', 'skillsync'),
        ]);
        echo "</div>";

        // Mandatory
        echo "<div class='col-md-2'>";
        echo "<label class='form-label'>" . __('Mandatory', 'skillsync') . "</label>";
        Dropdown::showYesNo('is_mandatory', 0);
        echo "</div>";

        echo "</div>"; // .row
        echo "</div>"; // .card-body

        echo "<div class='card-footer d-flex justify-content-end'>";
        echo "<button type='submit' name='add' value='1' class='btn btn-primary'>"
            . "<i class='ti ti-plus me-1'></i>" . _x('button', 'Add') . "</button>";
        echo "</div>";

        Html::closeForm();
        echo "</div>";
    }

    /**
     * Resolve all approved skills assigned to an active user according to the P2 resolution rule:
     *
     * Given active user U (is_active = 1, is_deleted = 0):
     * - Authorizations (p, e, r) in glpi_profiles_users define (p, E_row).
     * - Groups G_U in glpi_groups_users.
     * - Assignment A matches U iff there exists (p, E_row) such that:
     *     (A.profiles_id = 0 OR A.profiles_id = p)
     *     AND (A.groups_id = 0 OR A.groups_id in G_U)
     *     AND (E_A intersect E_row != empty)
     * - Union by skill_id with mandatory = MAX(A.is_mandatory).
     * - Latest approved version only; skills without an approved version are excluded.
     *
     * @param int $userId
     * @return array<int, array<string, mixed>>
     */
    public static function resolveSkillsForUser(int $userId): array
    {
        global $DB;

        if ($userId <= 0) {
            return [];
        }

        $userRow = $DB->request([
            'SELECT' => ['id', 'is_active', 'is_deleted'],
            'FROM'   => User::getTable(),
            'WHERE'  => [
                'id'         => $userId,
                'is_active'  => 1,
                'is_deleted' => 0,
            ],
            'LIMIT'  => 1,
        ])->current();

        if ($userRow === null) {
            return [];
        }

        $entitySonsCache = [];
        $expandEntity    = static function (int $entityId, bool $isRecursive) use (&$entitySonsCache): array {
            if (!$isRecursive) {
                return [$entityId];
            }
            if (!isset($entitySonsCache[$entityId])) {
                $sons = getSonsOf(Entity::getTable(), $entityId);
                $ids  = array_map('intval', array_values($sons));
                if (!in_array($entityId, $ids, true)) {
                    $ids[] = $entityId;
                }
                $entitySonsCache[$entityId] = array_values(array_unique($ids));
            }
            return $entitySonsCache[$entityId];
        };

        // 1. User's (profile, entity_scope) authorizations
        $userAuths    = [];
        $authIterator = $DB->request([
            'SELECT' => ['profiles_id', 'entities_id', 'is_recursive'],
            'FROM'   => Profile_User::getTable(),
            'WHERE'  => ['users_id' => $userId],
        ]);
        foreach ($authIterator as $auth) {
            $userAuths[] = [
                'profiles_id' => (int) $auth['profiles_id'],
                'entities'    => $expandEntity((int) $auth['entities_id'], (int) $auth['is_recursive'] === 1),
            ];
        }

        if ($userAuths === []) {
            return [];
        }

        // 2. User's groups
        $userGroups    = [];
        $groupIterator = $DB->request([
            'SELECT' => ['groups_id'],
            'FROM'   => Group_User::getTable(),
            'WHERE'  => ['users_id' => $userId],
        ]);
        foreach ($groupIterator as $grp) {
            $userGroups[(int) $grp['groups_id']] = true;
        }

        // 3. Candidate assignments on active, non-deleted skills & repositories
        $assignTable = self::getTable();
        $skillTable  = Skill::getTable();
        $repoTable   = Repository::getTable();

        $assignIterator = $DB->request([
            'SELECT' => [
                "{$assignTable}.plugin_skillsync_skills_id",
                "{$assignTable}.profiles_id",
                "{$assignTable}.groups_id",
                "{$assignTable}.entities_id",
                "{$assignTable}.is_recursive",
                "{$assignTable}.is_mandatory",
                "{$skillTable}.name AS skill_name",
                "{$skillTable}.slug AS skill_slug",
                "{$skillTable}.description AS skill_description",
            ],
            'FROM'       => $assignTable,
            'INNER JOIN' => [
                $skillTable => [
                    'ON' => [
                        $assignTable => 'plugin_skillsync_skills_id',
                        $skillTable  => 'id',
                    ],
                ],
                $repoTable => [
                    'ON' => [
                        $skillTable => 'plugin_skillsync_repositories_id',
                        $repoTable  => 'id',
                    ],
                ],
            ],
            'WHERE' => [
                "{$skillTable}.is_active"  => 1,
                "{$skillTable}.is_deleted" => 0,
                "{$repoTable}.is_active"   => 1,
                "{$repoTable}.is_deleted"  => 0,
            ],
            'ORDER' => ["{$skillTable}.name ASC", "{$skillTable}.id ASC"],
        ]);

        $matchedSkills = [];

        foreach ($assignIterator as $assign) {
            $assignGroupId = (int) $assign['groups_id'];
            if ($assignGroupId !== 0 && !isset($userGroups[$assignGroupId])) {
                continue;
            }

            $assignProfileId = (int) $assign['profiles_id'];
            $assignEntities  = $expandEntity(
                (int) $assign['entities_id'],
                (int) $assign['is_recursive'] === 1
            );

            $matchesAuth = false;
            foreach ($userAuths as $auth) {
                if ($assignProfileId !== 0 && $assignProfileId !== $auth['profiles_id']) {
                    continue;
                }
                if (array_intersect($assignEntities, $auth['entities']) !== []) {
                    $matchesAuth = true;
                    break;
                }
            }

            if (!$matchesAuth) {
                continue;
            }

            $skillId     = (int) $assign['plugin_skillsync_skills_id'];
            $isMandatory = (int) $assign['is_mandatory'] === 1;

            if (!isset($matchedSkills[$skillId])) {
                $matchedSkills[$skillId] = [
                    'id'          => $skillId,
                    'name'        => (string) $assign['skill_name'],
                    'slug'        => (string) $assign['skill_slug'],
                    'description' => (string) ($assign['skill_description'] ?? ''),
                    'mandatory'   => $isMandatory,
                ];
            } elseif ($isMandatory) {
                $matchedSkills[$skillId]['mandatory'] = true;
            }
        }

        // 4. Attach latest approved version; exclude skills without an approved version
        $resolved = [];
        foreach ($matchedSkills as $skillId => $skillData) {
            $version = SkillVersion::getLatestApprovedForSkill($skillId);
            if ($version === null) {
                continue;
            }

            $skillData['version'] = [
                'id'           => (int) $version['id'],
                'label'        => (string) ($version['version_label'] ?? ''),
                'commit_hash'  => (string) $version['commit_hash'],
                'content_hash' => (string) $version['content_hash'],
                'approved_at'  => (string) ($version['approved_at'] ?? ''),
            ];
            $resolved[] = $skillData;
        }

        return $resolved;
    }

    /**
     * Resolve a single skill for an active user, or return null if not assigned or not approved.
     *
     * @param int $userId
     * @param int $skillId
     * @return array<string, mixed>|null
     */
    public static function resolveSkillForUser(int $userId, int $skillId): ?array
    {
        foreach (self::resolveSkillsForUser($userId) as $skill) {
            if ((int) $skill['id'] === $skillId) {
                return $skill;
            }
        }

        return null;
    }

    /**
     * Escape text for safe HTML output.
     *
     * @param string $value
     * @return string
     */
    private static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
