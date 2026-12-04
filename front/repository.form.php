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
use GlpiPlugin\Skillsync\Repository;

$repo = new Repository();

if (isset($_POST['add'])) {
    $repo->check(-1, CREATE, $_POST);
    if ($newId = $repo->add($_POST)) {
        if ($_SESSION['glpibackcreated']) {
            Html::redirect($repo->getLinkURL());
        }
    }
    Html::back();
} elseif (isset($_POST['delete'])) {
    $repo->check($_POST['id'], DELETE);
    $repo->delete($_POST);
    $repo->redirectToList();
} elseif (isset($_POST['restore'])) {
    $repo->check($_POST['id'], DELETE);
    $repo->restore($_POST);
    $repo->redirectToList();
} elseif (isset($_POST['purge'])) {
    $repo->check($_POST['id'], PURGE);
    $repo->delete($_POST, true);
    $repo->redirectToList();
} elseif (isset($_POST['update'])) {
    $repo->check($_POST['id'], UPDATE);
    $repo->update($_POST);
    Html::back();
}

$id = (int) ($_GET['id'] ?? -1);
$repo->checkGlobal(READ);

Html::header(
    Repository::getTypeName(Session::getPluralNumber()),
    '',
    'tools',
    Menu::class,
    'repository'
);

$repo->display(['id' => $id]);

Html::footer();
