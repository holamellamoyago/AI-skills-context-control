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

use CommonGLPI;
use Profile as GlpiProfile;
use ProfileRight;
use Session;

/**
 * Manages Skill Sync rights and profile tab integration.
 */
class Profile extends GlpiProfile
{
    public const RIGHT_REPOSITORY = 'plugin_skillsync_repository';
    public const RIGHT_SKILL      = 'plugin_skillsync_skill';
    public const RIGHT_ASSIGNMENT = 'plugin_skillsync_assignment';
    public const RIGHT_APPROVE    = 'plugin_skillsync_approve';

    public static string $rightname = 'profile';

    /**
     * Return all right definitions for the rights matrix.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getAllRights(): array
    {
        return [
            [
                'itemtype' => self::class,
                'label'    => __('Repositories', 'skillsync'),
                'field'    => self::RIGHT_REPOSITORY,
                'rights'   => [
                    READ   => __('Read'),
                    UPDATE => __('Update'),
                    CREATE => __('Create'),
                    DELETE => __('Put in trashbin'),
                    PURGE  => __('Delete permanently'),
                ],
                'default'  => ALLSTANDARDRIGHT,
            ],
            [
                'itemtype' => self::class,
                'label'    => __('Skills catalog', 'skillsync'),
                'field'    => self::RIGHT_SKILL,
                'rights'   => [
                    READ   => __('Read'),
                    UPDATE => __('Update'),
                    PURGE  => __('Delete permanently'),
                ],
                'default'  => READ | UPDATE | PURGE,
            ],
            [
                'itemtype' => self::class,
                'label'    => __('Assignments', 'skillsync'),
                'field'    => self::RIGHT_ASSIGNMENT,
                'rights'   => [
                    READ   => __('Read'),
                    UPDATE => __('Update'),
                    CREATE => __('Create'),
                    DELETE => __('Put in trashbin'),
                    PURGE  => __('Delete permanently'),
                ],
                'default'  => ALLSTANDARDRIGHT,
            ],
            [
                'itemtype' => self::class,
                'label'    => __('Approve skills', 'skillsync'),
                'field'    => self::RIGHT_APPROVE,
                'rights'   => [
                    READ   => __('Read'),
                    UPDATE => __('Update'),
                ],
                'default'  => READ | UPDATE,
            ],
        ];
    }

    /**
     * Return list of right names registered by this plugin.
     *
     * @return array<int, string>
     */
    public static function getAllRightNames(): array
    {
        return [
            self::RIGHT_REPOSITORY,
            self::RIGHT_SKILL,
            self::RIGHT_ASSIGNMENT,
            self::RIGHT_APPROVE,
        ];
    }

    /**
     * Register all plugin rights in glpi_profilerights if missing.
     *
     * @return void
     */
    public static function initProfile(): void
    {
        global $DB;

        $existing = [];
        $iterator = $DB->request([
            'SELECT'   => ['name'],
            'DISTINCT' => true,
            'FROM'     => ProfileRight::getTable(),
            'WHERE'    => [
                'name' => self::getAllRightNames(),
            ],
        ]);
        foreach ($iterator as $row) {
            $existing[] = $row['name'];
        }

        $missing = array_values(array_diff(self::getAllRightNames(), $existing));
        if ($missing !== []) {
            ProfileRight::addProfileRights($missing);
        }
    }

    /**
     * Grant default rights to the Super-Admin profile on first install.
     *
     * @return void
     */
    public static function createFirstAccess(): void
    {
        global $DB;

        $iterator = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => GlpiProfile::getTable(),
            'WHERE'  => ['name' => 'Super-Admin'],
            'LIMIT'  => 1,
        ]);

        $profileRow = $iterator->current();
        if ($profileRow === null) {
            return;
        }

        $rights = [];
        foreach (self::getAllRights() as $right) {
            $rights[$right['field']] = $right['default'];
        }

        ProfileRight::updateProfileRights((int) $profileRow['id'], $rights);
    }

    /**
     * Remove plugin rights from the current PHP session.
     *
     * @return void
     */
    public static function removeRightsFromSession(): void
    {
        foreach (self::getAllRightNames() as $right) {
            if (isset($_SESSION['glpiactiveprofile'][$right])) {
                unset($_SESSION['glpiactiveprofile'][$right]);
            }
        }
    }

    /**
     * @param CommonGLPI $item
     * @param int $withtemplate
     * @return string|array<int, string>
     */
    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if ($item instanceof GlpiProfile && $item->getField('interface') === 'central') {
            return self::createTabEntry(__('Skill Sync', 'skillsync'));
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
        if ($item instanceof GlpiProfile) {
            $self = new self();
            $self->showForm((int) $item->getID());
        }

        return true;
    }

    /**
     * Display the plugin rights matrix for the given profile ID.
     *
     * @param int $profiles_id
     * @param array<string, mixed> $options
     * @return bool
     */
    public function showForm($profiles_id = 0, array $options = []): bool
    {
        $profile = new GlpiProfile();
        $profile->getFromDB($profiles_id);

        $canEdit = Session::haveRight('profile', UPDATE);

        if ($canEdit) {
            echo "<form method='post' action='" . GlpiProfile::getFormURL() . "'>";
        }

        $profile->displayRightsChoiceMatrix(self::getAllRights(), [
            'canedit'       => $canEdit,
            'default_class' => 'tab_bg_2',
            'title'         => __('Skill Sync', 'skillsync'),
        ]);

        if ($canEdit) {
            echo "<div class='center'>";
            echo \Html::hidden('id', ['value' => $profiles_id]);
            echo \Html::submit(_sx('button', 'Save'), ['name' => 'update', 'class' => 'btn btn-primary']);
            echo '</div>';
            \Html::closeForm();
        }

        return true;
    }
}
