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
use Session;

/**
 * Defines the Skill Sync entry in the GLPI Tools menu.
 */
class Menu extends CommonGLPI
{
    /**
     * @return string
     */
    public static function getMenuName(): string
    {
        return __('Skill Sync', 'skillsync');
    }

    /**
     * @return string
     */
    public static function getIcon(): string
    {
        return 'ti ti-sparkles';
    }

    /**
     * @return array<string, mixed>|false
     */
    public static function getMenuContent()
    {
        if (
            !Session::haveRightsOr(Profile::RIGHT_REPOSITORY, [READ, UPDATE, CREATE])
            && !Session::haveRight(Profile::RIGHT_SKILL, READ)
            && !Session::haveRight(Profile::RIGHT_ASSIGNMENT, READ)
            && !Session::haveRight(Profile::RIGHT_APPROVE, READ)
            && !Session::getLoginUserID()
        ) {
            return false;
        }

        return [
            'title'   => self::getMenuName(),
            'page'    => '/plugins/skillsync/',
            'icon'    => self::getIcon(),
            'options' => [],
        ];
    }
}
