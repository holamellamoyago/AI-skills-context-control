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

/**
 * Automatic action handler for scanning configured Skill Sync Git repositories.
 */
class CronTask extends CommonGLPI
{
    public const TASK_SCAN_REPOSITORIES = 'ScanRepositories';

    /**
     * Return task metadata expected by GLPI's CronTask scheduler.
     *
     * @param string $name
     * @return array{description?: string, parameter?: string}
     */
    public static function cronInfo(string $name): array
    {
        return match ($name) {
            self::TASK_SCAN_REPOSITORIES => [
                'description' => __('Scan Skill Sync Git repositories for new or updated skills', 'skillsync'),
            ],
            default => [],
        };
    }

    /**
     * Execute scheduled scan across all active, non-deleted repositories.
     *
     * @param \CronTask $task
     * @return int 1 if work was performed, 0 if nothing to do, -1 if all repositories failed
     */
    public static function cronScanRepositories(\CronTask $task): int
    {
        global $DB;

        $iterator = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => Repository::getTable(),
            'WHERE'  => [
                'is_active'  => 1,
                'is_deleted' => 0,
            ],
            'ORDER'  => ['id ASC'],
        ]);

        $total     = 0;
        $succeeded = 0;
        $versions  = 0;

        foreach ($iterator as $row) {
            $repo = new Repository();
            if (!$repo->getFromDB((int) $row['id'])) {
                continue;
            }

            $total++;
            $result = GitReader::syncRepository($repo);
            if ($result['success']) {
                $succeeded++;
                $versions += $result['versions_created'];
                $task->addVolume($result['versions_created']);
            } else {
                $task->log(sprintf(
                    'Repository #%d (%s) failed: %s',
                    (int) $repo->getID(),
                    (string) ($repo->fields['name'] ?? ''),
                    (string) ($result['error'] ?? 'unknown error')
                ));
            }
        }

        if ($total === 0) {
            return 0;
        }

        if ($succeeded === 0) {
            return -1;
        }

        $task->log(sprintf(
            'Scanned %d/%d repositories, created %d pending version(s).',
            $succeeded,
            $total,
            $versions
        ));

        return 1;
    }
}
