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
use Dropdown;
use Entity;
use Html;

/**
 * Read-only catalog entry for a Claude Code skill discovered in a Repository.
 */
class Skill extends CommonDBTM
{
    public static string $rightname = Profile::RIGHT_SKILL;
    public bool $dohistory = true;

    /**
     * @param int $nb
     * @return string
     */
    public static function getTypeName($nb = 0): string
    {
        return _n('Skill', 'Skills', $nb, 'skillsync');
    }

    /**
     * @return string
     */
    public static function getIcon(): string
    {
        return 'ti ti-sparkles';
    }

    /**
     * Skills are populated only by repository scanning, never created manually.
     *
     * @return bool
     */
    public static function canCreate(): bool
    {
        return false;
    }

    /**
     * Skill metadata comes from SKILL.md and is read-only in the GLPI UI.
     *
     * @return bool
     */
    public static function canUpdate(): bool
    {
        return false;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<int|string, string>
     */
    public function defineTabs($options = []): array
    {
        $ong = [];
        $this->addDefaultFormTab($ong);
        $this->addStandardTab('Log', $ong, $options);

        return $ong;
    }

    /**
     * Display read-only skill details.
     *
     * @param int $ID
     * @param array<string, mixed> $options
     * @return bool
     */
    public function showForm($ID, array $options = []): bool
    {
        $this->initForm($ID, $options);

        $formOptions = array_merge($options, ['canedit' => false]);
        $this->showFormHeader($formOptions);

        $repo = new Repository();
        $repoLink = '-';
        $repoId = (int) ($this->fields['plugin_skillsync_repositories_id'] ?? 0);
        if ($repoId > 0 && $repo->getFromDB($repoId)) {
            $repoLink = $repo->getLink();
        }

        echo "<tr class='tab_bg_1'>";
        echo "<td>" . __('Name') . "</td>";
        echo "<td><strong>" . Html::entities_deep((string) ($this->fields['name'] ?? '')) . "</strong></td>";
        echo "<td>" . Repository::getTypeName(1) . "</td>";
        echo "<td>" . $repoLink . "</td>";
        echo "</tr>";

        echo "<tr class='tab_bg_1'>";
        echo "<td>" . __('Slug', 'skillsync') . "</td>";
        echo "<td><code>" . Html::entities_deep((string) ($this->fields['slug'] ?? '')) . "</code></td>";
        echo "<td>" . __('Active') . "</td>";
        echo "<td>" . Dropdown::getYesNo((int) ($this->fields['is_active'] ?? 0)) . "</td>";
        echo "</tr>";

        echo "<tr class='tab_bg_1'>";
        echo "<td>" . __('Path in repository', 'skillsync') . "</td>";
        echo "<td colspan='3'><code>" . Html::entities_deep((string) ($this->fields['path'] ?? '')) . "</code></td>";
        echo "</tr>";

        echo "<tr class='tab_bg_1'>";
        echo "<td>" . __('Description') . "</td>";
        echo "<td colspan='3'>" . nl2br(Html::entities_deep((string) ($this->fields['description'] ?? ''))) . "</td>";
        echo "</tr>";

        $this->showFormButtons([
            'canedit' => false,
            'candel'  => static::canPurge(),
        ]);

        return true;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function rawSearchOptions(): array
    {
        $tab = parent::rawSearchOptions();

        $tab[] = [
            'id'            => '3',
            'table'         => static::getTable(),
            'field'         => 'slug',
            'name'          => __('Slug', 'skillsync'),
            'datatype'      => 'string',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => '4',
            'table'         => static::getTable(),
            'field'         => 'path',
            'name'          => __('Path in repository', 'skillsync'),
            'datatype'      => 'string',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => '5',
            'table'         => static::getTable(),
            'field'         => 'description',
            'name'          => __('Description'),
            'datatype'      => 'text',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => '6',
            'table'         => Repository::getTable(),
            'field'         => 'name',
            'name'          => Repository::getTypeName(1),
            'datatype'      => 'dropdown',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => '7',
            'table'         => static::getTable(),
            'field'         => 'is_active',
            'name'          => __('Active'),
            'datatype'      => 'bool',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => '80',
            'table'         => Entity::getTable(),
            'field'         => 'completename',
            'name'          => Entity::getTypeName(1),
            'datatype'      => 'dropdown',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => '86',
            'table'         => static::getTable(),
            'field'         => 'is_recursive',
            'name'          => __('Child entities'),
            'datatype'      => 'bool',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => '19',
            'table'         => static::getTable(),
            'field'         => 'date_mod',
            'name'          => __('Last update'),
            'datatype'      => 'datetime',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => '121',
            'table'         => static::getTable(),
            'field'         => 'date_creation',
            'name'          => __('Creation date'),
            'datatype'      => 'datetime',
            'massiveaction' => false,
        ];

        return $tab;
    }
}
