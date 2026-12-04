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
use GlpiPlugin\Skillsync\SkillVersion;

$version = new SkillVersion();

if (isset($_POST['approve'])) {
    $id = (int) ($_POST['id'] ?? 0);
    $version->check($id, UPDATE);
    if ($version->approve($id, (int) Session::getLoginUserID(), (string) ($_POST['approval_comment'] ?? ''))) {
        Session::addMessageAfterRedirect(__('Skill version approved.', 'skillsync'), false, INFO);
    }
    Html::back();
} elseif (isset($_POST['reject'])) {
    $id = (int) ($_POST['id'] ?? 0);
    $version->check($id, UPDATE);
    if ($version->reject($id, (int) Session::getLoginUserID(), (string) ($_POST['approval_comment'] ?? ''))) {
        Session::addMessageAfterRedirect(__('Skill version rejected.', 'skillsync'), false, INFO);
    }
    Html::back();
} elseif (isset($_POST['retire'])) {
    $id = (int) ($_POST['id'] ?? 0);
    $version->check($id, UPDATE);
    if ($version->retire($id, (int) Session::getLoginUserID(), (string) ($_POST['approval_comment'] ?? ''))) {
        Session::addMessageAfterRedirect(__('Skill version retired.', 'skillsync'), false, INFO);
    }
    Html::back();
}

$id = (int) ($_GET['id'] ?? -1);
$version->check($id, READ);

Html::header(
    SkillVersion::getTypeName(Session::getPluralNumber()),
    '',
    'tools',
    Menu::class,
    'skill'
);

$version->display(['id' => $id]);

Html::footer();
