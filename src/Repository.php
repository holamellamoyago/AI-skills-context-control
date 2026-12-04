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
use GLPIKey;
use Html;
use Session;

/**
 * External Git repository containing Claude Code skills.
 */
class Repository extends CommonDBTM
{
    public const AUTH_NONE    = 'none';
    public const AUTH_TOKEN   = 'token';
    public const AUTH_SSH_KEY = 'ssh_key';

    public static string $rightname = Profile::RIGHT_REPOSITORY;
    public bool $dohistory = true;

    /**
     * @param int $nb
     * @return string
     */
    public static function getTypeName($nb = 0): string
    {
        return _n('Repository', 'Repositories', $nb, 'skillsync');
    }

    /**
     * @return string
     */
    public static function getIcon(): string
    {
        return 'ti ti-git-branch';
    }

    /**
     * Return supported Git authentication types.
     *
     * @return array<string, string>
     */
    public static function getAuthTypes(): array
    {
        return [
            self::AUTH_NONE    => __('None (public repository)', 'skillsync'),
            self::AUTH_TOKEN   => __('HTTPS Token (PAT / Deploy Token)', 'skillsync'),
            self::AUTH_SSH_KEY => __('SSH Private Key', 'skillsync'),
        ];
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
     * Validate and encrypt auth_secret before inserting a repository.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|false
     */
    public function prepareInputForAdd($input)
    {
        if (empty(trim((string) ($input['name'] ?? '')))) {
            Session::addMessageAfterRedirect(__('Repository name is required.', 'skillsync'), false, ERROR);
            return false;
        }

        if (empty(trim((string) ($input['url'] ?? '')))) {
            Session::addMessageAfterRedirect(__('Repository URL is required.', 'skillsync'), false, ERROR);
            return false;
        }

        $input['name']   = trim((string) $input['name']);
        $input['url']    = trim((string) $input['url']);
        $input['branch'] = trim((string) ($input['branch'] ?? '')) ?: 'main';

        $authType = (string) ($input['auth_type'] ?? self::AUTH_NONE);
        if (!array_key_exists($authType, self::getAuthTypes())) {
            $authType = self::AUTH_NONE;
        }
        $input['auth_type'] = $authType;

        if ($authType === self::AUTH_NONE || empty($input['auth_secret'])) {
            $input['auth_secret'] = '';
        } else {
            $input['auth_secret'] = (new GLPIKey())->encrypt((string) $input['auth_secret']);
        }

        return $input;
    }

    /**
     * Validate and encrypt auth_secret before updating a repository.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|false
     */
    public function prepareInputForUpdate($input)
    {
        if (array_key_exists('name', $input) && empty(trim((string) $input['name']))) {
            Session::addMessageAfterRedirect(__('Repository name is required.', 'skillsync'), false, ERROR);
            return false;
        }

        if (array_key_exists('url', $input) && empty(trim((string) $input['url']))) {
            Session::addMessageAfterRedirect(__('Repository URL is required.', 'skillsync'), false, ERROR);
            return false;
        }

        if (isset($input['name'])) {
            $input['name'] = trim((string) $input['name']);
        }
        if (isset($input['url'])) {
            $input['url'] = trim((string) $input['url']);
        }
        if (isset($input['branch'])) {
            $input['branch'] = trim((string) $input['branch']) ?: 'main';
        }

        if (isset($input['auth_type']) && !array_key_exists((string) $input['auth_type'], self::getAuthTypes())) {
            $input['auth_type'] = self::AUTH_NONE;
        }

        $effectiveAuthType = (string) ($input['auth_type'] ?? $this->fields['auth_type'] ?? self::AUTH_NONE);

        if (!empty($input['_blank_auth_secret']) || $effectiveAuthType === self::AUTH_NONE) {
            $input['auth_secret'] = '';
        } elseif (array_key_exists('auth_secret', $input)) {
            if ((string) $input['auth_secret'] === '') {
                unset($input['auth_secret']);
            } else {
                $input['auth_secret'] = (new GLPIKey())->encrypt((string) $input['auth_secret']);
            }
        }

        return $input;
    }

    /**
     * Decrypt the stored authentication secret for internal Git operations.
     *
     * @return string
     */
    public function getDecryptedSecret(): string
    {
        $stored = (string) ($this->fields['auth_secret'] ?? '');
        if ($stored === '') {
            return '';
        }

        return (string) ((new GLPIKey())->decrypt($stored) ?? '');
    }

    /**
     * Display repository creation/edit form without ever exposing auth_secret.
     *
     * @param int $ID
     * @param array<string, mixed> $options
     * @return bool
     */
    public function showForm($ID, array $options = []): bool
    {
        $encryptionKey = new GLPIKey();
        if ($encryptionKey->hasReadErrors()) {
            $encryptionKey->showReadErrors();
            return false;
        }

        $this->initForm($ID, $options);
        $this->showFormHeader($options);

        $isNew      = ($ID <= 0);
        $hasSecret  = !$isNew && !empty($this->fields['auth_secret']);
        $authType   = (string) ($this->fields['auth_type'] ?: self::AUTH_NONE);

        echo "<tr class='tab_bg_1'>";
        echo "<td><label for='skillsync_repo_name'>" . __('Name') . "</label></td>";
        echo "<td>";
        echo Html::input('name', [
            'id'       => 'skillsync_repo_name',
            'value'    => $this->fields['name'] ?? '',
            'required' => true,
        ]);
        echo "</td>";
        echo "<td><label for='dropdown_is_active'>" . __('Active') . "</label></td>";
        echo "<td>";
        Dropdown::showYesNo('is_active', $this->fields['is_active'] ?? 1);
        echo "</td>";
        echo "</tr>";

        echo "<tr class='tab_bg_1'>";
        echo "<td><label for='skillsync_repo_url'>" . __('Repository URL', 'skillsync') . "</label></td>";
        echo "<td>";
        echo Html::input('url', [
            'id'       => 'skillsync_repo_url',
            'value'    => $this->fields['url'] ?? '',
            'size'     => 60,
            'required' => true,
        ]);
        echo "</td>";
        echo "<td><label for='skillsync_repo_branch'>" . __('Branch', 'skillsync') . "</label></td>";
        echo "<td>";
        echo Html::input('branch', [
            'id'    => 'skillsync_repo_branch',
            'value' => ($this->fields['branch'] ?? '') !== '' ? $this->fields['branch'] : 'main',
        ]);
        echo "</td>";
        echo "</tr>";

        echo "<tr class='tab_bg_1'>";
        echo "<td><label for='dropdown_auth_type'>" . __('Authentication type', 'skillsync') . "</label></td>";
        echo "<td>";
        Dropdown::showFromArray('auth_type', self::getAuthTypes(), [
            'value' => $authType,
        ]);
        echo "</td>";
        echo "<td><label for='skillsync_auth_secret'>" . __('Access token / secret', 'skillsync') . "</label></td>";
        echo "<td>";
        $placeholder = $hasSecret
            ? __('Secret stored (leave blank to keep)', 'skillsync')
            : __('Enter token or private key', 'skillsync');
        echo "<input type='password' id='skillsync_auth_secret' name='auth_secret' value='' "
            . "autocomplete='new-password' class='form-control' placeholder='" . Html::entities_deep($placeholder) . "'>";
        if ($hasSecret) {
            echo "<div class='mt-1'>";
            echo "<label class='form-check form-check-inline'>";
            echo "<input type='checkbox' class='form-check-input' name='_blank_auth_secret' value='1'> ";
            echo "<span class='form-check-label'>" . __('Clear stored secret', 'skillsync') . "</span>";
            echo "</label>";
            echo "</div>";
        }
        echo "</td>";
        echo "</tr>";

        if (!$isNew) {
            echo "<tr class='tab_bg_1'>";
            echo "<td>" . __('Last sync', 'skillsync') . "</td>";
            echo "<td>" . Html::convDateTime($this->fields['last_sync_at'] ?? null) . "</td>";
            echo "<td>" . __('Last commit', 'skillsync') . "</td>";
            echo "<td><code>" . Html::entities_deep((string) ($this->fields['last_commit'] ?? '-')) . "</code></td>";
            echo "</tr>";

            if (!empty($this->fields['last_error'])) {
                echo "<tr class='tab_bg_1'>";
                echo "<td>" . __('Last error', 'skillsync') . "</td>";
                echo "<td colspan='3'><div class='alert alert-danger mb-0'>"
                    . nl2br(Html::entities_deep((string) $this->fields['last_error']))
                    . "</div></td>";
                echo "</tr>";
            }
        }

        $this->showFormButtons($options);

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
            'field'         => 'url',
            'name'          => __('Repository URL', 'skillsync'),
            'datatype'      => 'string',
        ];

        $tab[] = [
            'id'            => '4',
            'table'         => static::getTable(),
            'field'         => 'branch',
            'name'          => __('Branch', 'skillsync'),
            'datatype'      => 'string',
        ];

        $tab[] = [
            'id'            => '5',
            'table'         => static::getTable(),
            'field'         => 'auth_type',
            'name'          => __('Authentication type', 'skillsync'),
            'datatype'      => 'string',
        ];

        $tab[] = [
            'id'            => '6',
            'table'         => static::getTable(),
            'field'         => 'is_active',
            'name'          => __('Active'),
            'datatype'      => 'bool',
        ];

        $tab[] = [
            'id'            => '7',
            'table'         => static::getTable(),
            'field'         => 'last_sync_at',
            'name'          => __('Last sync', 'skillsync'),
            'datatype'      => 'datetime',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => '8',
            'table'         => static::getTable(),
            'field'         => 'last_commit',
            'name'          => __('Last commit', 'skillsync'),
            'datatype'      => 'string',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'       => '80',
            'table'    => Entity::getTable(),
            'field'    => 'completename',
            'name'     => Entity::getTypeName(1),
            'datatype' => 'dropdown',
        ];

        $tab[] = [
            'id'       => '86',
            'table'    => static::getTable(),
            'field'    => 'is_recursive',
            'name'     => __('Child entities'),
            'datatype' => 'bool',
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
