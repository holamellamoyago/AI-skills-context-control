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

use GlpiPlugin\Skillsync\Menu;
use GlpiPlugin\Skillsync\Profile;
use GlpiPlugin\Skillsync\Skill;

Session::checkRight(Profile::RIGHT_SKILL, READ);

Html::header(
    Skill::getTypeName(Session::getPluralNumber()),
    '',
    'tools',
    Menu::class,
    'skill'
);

Search::show(Skill::class);

Html::footer();
