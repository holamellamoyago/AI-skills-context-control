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
use Html;
use RuntimeException;
use Session;
use User;

/**
 * Immutable skill version tied to a Git commit and SHA-256 content hash.
 *
 * Handles approval workflow (pending -> approved/rejected, approved -> retired),
 * diffing against the previous approved version, and disk hash verification.
 */
class SkillVersion extends CommonDBTM
{
    public const STATUS_PENDING  = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_RETIRED  = 'retired';

    public static string $rightname = Profile::RIGHT_APPROVE;
    public bool $dohistory = true;

    /**
     * @param int $nb
     * @return string
     */
    public static function getTypeName($nb = 0): string
    {
        return _n('Skill version', 'Skill versions', $nb, 'skillsync');
    }

    /**
     * @return string
     */
    public static function getIcon(): string
    {
        return 'ti ti-git-commit';
    }

    /**
     * Versions are created only by repository scanning.
     *
     * @return bool
     */
    public static function canCreate(): bool
    {
        return false;
    }

    /**
     * Versions are immutable audit records.
     *
     * @return bool
     */
    public static function canDelete(): bool
    {
        return false;
    }

    /**
     * Versions are immutable audit records.
     *
     * @return bool
     */
    public static function canPurge(): bool
    {
        return false;
    }

    /**
     * Return translated status label.
     *
     * @param string $status
     * @return string
     */
    public static function getStatusLabel(string $status): string
    {
        return match ($status) {
            self::STATUS_PENDING  => __('Pending', 'skillsync'),
            self::STATUS_APPROVED => __('Approved', 'skillsync'),
            self::STATUS_REJECTED => __('Rejected', 'skillsync'),
            self::STATUS_RETIRED  => __('Retired', 'skillsync'),
            default               => $status,
        };
    }

    /**
     * Return Bootstrap badge class for a status.
     *
     * @param string $status
     * @return string
     */
    public static function getStatusBadgeClass(string $status): string
    {
        return match ($status) {
            self::STATUS_PENDING  => 'bg-warning text-dark',
            self::STATUS_APPROVED => 'bg-success text-white',
            self::STATUS_REJECTED => 'bg-danger text-white',
            self::STATUS_RETIRED  => 'bg-secondary text-white',
            default               => 'bg-secondary text-white',
        };
    }

    /**
     * Return the latest approved version row for a skill, or null if none exists.
     *
     * @param int $skillId
     * @return array<string, mixed>|null
     */
    public static function getLatestApprovedForSkill(int $skillId): ?array
    {
        global $DB;

        $row = $DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => [
                'plugin_skillsync_skills_id' => $skillId,
                'status'                     => self::STATUS_APPROVED,
            ],
            'ORDER' => ['approved_at DESC', 'id DESC'],
            'LIMIT' => 1,
        ])->current();

        return $row ?: null;
    }

    /**
     * Return the previous approved version for a skill excluding a given version ID.
     *
     * @param int $skillId
     * @param int $excludeVersionId
     * @return array<string, mixed>|null
     */
    public static function getPreviousApprovedVersion(int $skillId, int $excludeVersionId): ?array
    {
        global $DB;

        $row = $DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => [
                'plugin_skillsync_skills_id' => $skillId,
                'status'                     => self::STATUS_APPROVED,
                'id'                         => ['!=', $excludeVersionId],
            ],
            'ORDER' => ['approved_at DESC', 'id DESC'],
            'LIMIT' => 1,
        ])->current();

        return $row ?: null;
    }

    /**
     * Recompute the SHA-256 content_hash on disk and compare with the stored hash.
     *
     * When HEAD matches the version's commit_hash, reads directly from the working tree
     * on disk so any local tampering is detected and blocked. When HEAD has moved to a
     * newer commit, reads the immutable tree at commit_hash from git object storage and
     * verifies its content_hash against the stored hash.
     *
     * @param int $versionId
     * @return array{valid: bool, computed_hash: ?string, expected_hash: string, files: array<int, array{path: string, content: string, sha256: string}>, error: ?string}
     */
    public static function verifyDiskHash(int $versionId): array
    {
        $version = new self();
        if (!$version->getFromDB($versionId)) {
            return [
                'valid'         => false,
                'computed_hash' => null,
                'expected_hash' => '',
                'files'         => [],
                'error'         => __('Skill version not found.', 'skillsync'),
            ];
        }

        $expectedHash = (string) ($version->fields['content_hash'] ?? '');
        $commitHash   = (string) ($version->fields['commit_hash'] ?? '');

        try {
            $ctx        = self::resolveDiskContext($version->fields);
            $headCommit = GitReader::getHeadCommit($ctx['repo_dir']);

            if ($headCommit === $commitHash) {
                if (!is_dir($ctx['skill_abs_dir'])) {
                    throw new RuntimeException(__('Skill directory missing on disk.', 'skillsync'));
                }
                $files = GitReader::readRegularFilesFromDir($ctx['skill_abs_dir']);
            } else {
                $files = GitReader::readFilesAtCommit($ctx['repo_dir'], $commitHash, $ctx['skill_rel_path']);
            }

            if ($files === []) {
                throw new RuntimeException(__('No skill files found for this version.', 'skillsync'));
            }

            $computedHash = GitReader::computeContentHashFromFiles($files);
            if (!hash_equals($expectedHash, $computedHash)) {
                return [
                    'valid'         => false,
                    'computed_hash' => $computedHash,
                    'expected_hash' => $expectedHash,
                    'files'         => [],
                    'error'         => __('Content hash mismatch: files on disk were altered after scanning.', 'skillsync'),
                ];
            }

            return [
                'valid'         => true,
                'computed_hash' => $computedHash,
                'expected_hash' => $expectedHash,
                'files'         => $files,
                'error'         => null,
            ];
        } catch (\Throwable $e) {
            return [
                'valid'         => false,
                'computed_hash' => null,
                'expected_hash' => $expectedHash,
                'files'         => [],
                'error'         => $e->getMessage(),
            ];
        }
    }

    /**
     * Return verified files for a version, throwing if unapproved or hash verification fails.
     *
     * @param int $versionId
     * @param bool $requireApproved
     * @return array<int, array{path: string, content: string, sha256: string}>
     */
    public static function getVerifiedFiles(int $versionId, bool $requireApproved = true): array
    {
        $version = new self();
        if (!$version->getFromDB($versionId)) {
            throw new RuntimeException('Skill version not found.');
        }

        if ($requireApproved && ($version->fields['status'] ?? '') !== self::STATUS_APPROVED) {
            throw new RuntimeException('Skill version is not approved for distribution.');
        }

        $check = self::verifyDiskHash($versionId);
        if (!$check['valid']) {
            throw new RuntimeException($check['error'] ?? 'Content hash verification failed.');
        }

        return $check['files'];
    }

    /**
     * Approve a pending version after verifying disk hash integrity.
     *
     * @param int $versionId
     * @param int $approverId
     * @param string $comment
     * @return bool
     */
    public function approve(int $versionId, int $approverId, string $comment = ''): bool
    {
        return $this->transitionStatus($versionId, self::STATUS_APPROVED, $approverId, $comment);
    }

    /**
     * Reject a pending version.
     *
     * @param int $versionId
     * @param int $approverId
     * @param string $comment
     * @return bool
     */
    public function reject(int $versionId, int $approverId, string $comment = ''): bool
    {
        return $this->transitionStatus($versionId, self::STATUS_REJECTED, $approverId, $comment);
    }

    /**
     * Retire an approved version so it is no longer distributed.
     *
     * @param int $versionId
     * @param int $approverId
     * @param string $comment
     * @return bool
     */
    public function retire(int $versionId, int $approverId, string $comment = ''): bool
    {
        return $this->transitionStatus($versionId, self::STATUS_RETIRED, $approverId, $comment);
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
     * Render the versions list table inside a Skill's tab.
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

        $iterator = $DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => ['plugin_skillsync_skills_id' => $skillId],
            'ORDER' => ['id DESC'],
        ]);

        echo "<div class='spaced'>";
        echo "<table class='tab_cadre_fixehov'>";
        echo "<tr>";
        echo "<th>" . __('Version', 'skillsync') . "</th>";
        echo "<th>" . __('Commit', 'skillsync') . "</th>";
        echo "<th>" . __('Content hash', 'skillsync') . "</th>";
        echo "<th>" . __('Status') . "</th>";
        echo "<th>" . __('Approver', 'skillsync') . "</th>";
        echo "<th>" . __('Approval date', 'skillsync') . "</th>";
        echo "<th>" . __('Comment', 'skillsync') . "</th>";
        echo "<th>" . __('Actions', 'skillsync') . "</th>";
        echo "</tr>";

        if (count($iterator) === 0) {
            echo "<tr class='tab_bg_1'><td colspan='8' class='center'>" . __('No versions found.', 'skillsync') . "</td></tr>";
        } else {
            foreach ($iterator as $row) {
                $verId      = (int) $row['id'];
                $label      = trim((string) ($row['version_label'] ?? ''));
                $displayRef = $label !== '' ? $label : ('#' . $verId);
                $url        = self::getFormURLWithID($verId);
                $status     = (string) $row['status'];
                $badgeClass = self::getStatusBadgeClass($status);

                $approverHtml = '-';
                if ((int) $row['users_id_approver'] > 0) {
                    $user = new User();
                    if ($user->getFromDB((int) $row['users_id_approver'])) {
                        $approverHtml = $user->getLink();
                    }
                }

                echo "<tr class='tab_bg_1'>";
                echo "<td><a href='" . self::esc($url) . "'>" . self::esc($displayRef) . "</a></td>";
                echo "<td><code>" . self::esc(substr((string) $row['commit_hash'], 0, 10)) . "</code></td>";
                echo "<td><code>" . self::esc(substr((string) $row['content_hash'], 0, 12)) . "</code></td>";
                echo "<td><span class='badge {$badgeClass}'>" . self::esc(self::getStatusLabel($status)) . "</span></td>";
                echo "<td>{$approverHtml}</td>";
                echo "<td>" . Html::convDateTime((string) ($row['approved_at'] ?? '')) . "</td>";
                echo "<td>" . self::esc((string) ($row['approval_comment'] ?? '')) . "</td>";
                echo "<td><a class='btn btn-sm btn-outline-primary' href='" . self::esc($url) . "'>"
                    . __('Review / Diff', 'skillsync') . "</a></td>";
                echo "</tr>";
            }
        }

        echo "</table>";
        echo "</div>";
    }

    /**
     * Display version details, hash verification status, diff vs previous approved version,
     * and approval/rejection/retirement actions protected by RIGHT_APPROVE (UPDATE).
     *
     * @param int $ID
     * @param array<string, mixed> $options
     * @return bool
     */
    public function showForm($ID, array $options = []): bool
    {
        $this->initForm($ID, $options);
        if ($this->isNewID($ID)) {
            return false;
        }

        $skillId  = (int) ($this->fields['plugin_skillsync_skills_id'] ?? 0);
        $skill    = new Skill();
        $skillUrl = '-';
        if ($skillId > 0 && $skill->getFromDB($skillId)) {
            $skillUrl = $skill->getLink();
        }

        $status     = (string) ($this->fields['status'] ?? '');
        $badgeClass = self::getStatusBadgeClass($status);
        $hashCheck  = self::verifyDiskHash((int) $ID);

        $approverHtml = '-';
        $approverId   = (int) ($this->fields['users_id_approver'] ?? 0);
        if ($approverId > 0) {
            $user = new User();
            if ($user->getFromDB($approverId)) {
                $approverHtml = $user->getLink();
            }
        }

        echo "<div class='spaced'>";
        echo "<table class='tab_cadre_fixe'>";
        echo "<tr><th colspan='4'>" . self::getTypeName(1) . " #" . (int) $ID . "</th></tr>";

        echo "<tr class='tab_bg_1'>";
        echo "<td>" . Skill::getTypeName(1) . "</td>";
        echo "<td>{$skillUrl}</td>";
        echo "<td>" . __('Status') . "</td>";
        echo "<td><span class='badge {$badgeClass}'>" . self::esc(self::getStatusLabel($status)) . "</span></td>";
        echo "</tr>";

        echo "<tr class='tab_bg_1'>";
        echo "<td>" . __('Version label', 'skillsync') . "</td>";
        echo "<td>" . self::esc((string) ($this->fields['version_label'] ?? '-')) . "</td>";
        echo "<td>" . __('Commit', 'skillsync') . "</td>";
        echo "<td><code>" . self::esc((string) ($this->fields['commit_hash'] ?? '')) . "</code></td>";
        echo "</tr>";

        echo "<tr class='tab_bg_1'>";
        echo "<td>" . __('Stored content hash', 'skillsync') . "</td>";
        echo "<td colspan='3'><code>" . self::esc((string) ($this->fields['content_hash'] ?? '')) . "</code></td>";
        echo "</tr>";

        echo "<tr class='tab_bg_1'>";
        echo "<td>" . __('Disk hash verification', 'skillsync') . "</td>";
        echo "<td colspan='3'>";
        if ($hashCheck['valid']) {
            echo "<span class='badge bg-success text-white'>" . __('Verified on disk', 'skillsync') . "</span>";
        } else {
            echo "<div class='alert alert-danger mb-0'>";
            echo "<strong>" . __('Hash verification failed — blocked!', 'skillsync') . "</strong><br>";
            echo self::esc((string) ($hashCheck['error'] ?? ''));
            if ($hashCheck['computed_hash'] !== null) {
                echo "<br><small>Computed: <code>" . self::esc($hashCheck['computed_hash']) . "</code></small>";
            }
            echo "</div>";
        }
        echo "</td>";
        echo "</tr>";

        echo "<tr class='tab_bg_1'>";
        echo "<td>" . __('Approver', 'skillsync') . "</td>";
        echo "<td>{$approverHtml}</td>";
        echo "<td>" . __('Approval date', 'skillsync') . "</td>";
        echo "<td>" . Html::convDateTime((string) ($this->fields['approved_at'] ?? '')) . "</td>";
        echo "</tr>";

        echo "<tr class='tab_bg_1'>";
        echo "<td>" . __('Approval comment', 'skillsync') . "</td>";
        echo "<td colspan='3'>" . nl2br(self::esc((string) ($this->fields['approval_comment'] ?? ''))) . "</td>";
        echo "</tr>";

        echo "</table>";

        $this->renderApprovalActions((int) $ID, $status, $hashCheck['valid']);
        $this->renderDiffSection($skillId, (int) $ID);

        echo "</div>";

        return true;
    }

    /**
     * Render approve/reject/retire buttons when user holds RIGHT_APPROVE UPDATE.
     *
     * @param int $versionId
     * @param string $status
     * @param bool $hashValid
     * @return void
     */
    private function renderApprovalActions(int $versionId, string $status, bool $hashValid): void
    {
        if (!Session::haveRight(Profile::RIGHT_APPROVE, UPDATE)) {
            return;
        }

        if ($status !== self::STATUS_PENDING && $status !== self::STATUS_APPROVED) {
            return;
        }

        echo "<form method='post' action='" . self::esc(self::getFormURL()) . "' class='mt-3'>";
        echo Html::hidden('id', ['value' => $versionId]);
        echo "<table class='tab_cadre_fixe'>";
        echo "<tr><th colspan='2'>" . __('Approval decision', 'skillsync') . "</th></tr>";
        echo "<tr class='tab_bg_1'>";
        echo "<td>" . __('Comment', 'skillsync') . "</td>";
        echo "<td><textarea name='approval_comment' rows='2' class='form-control'></textarea></td>";
        echo "</tr>";
        echo "<tr class='tab_bg_2'><td colspan='2' class='center'>";

        if ($status === self::STATUS_PENDING) {
            $disabled = $hashValid ? '' : ' disabled';
            echo "<button type='submit' name='approve' value='1' class='btn btn-success me-2'{$disabled}>"
                . __('Approve', 'skillsync') . "</button>";
            echo "<button type='submit' name='reject' value='1' class='btn btn-danger'>"
                . __('Reject', 'skillsync') . "</button>";
        } elseif ($status === self::STATUS_APPROVED) {
            echo "<button type='submit' name='retire' value='1' class='btn btn-warning'>"
                . __('Retire', 'skillsync') . "</button>";
        }

        echo "</td></tr>";
        echo "</table>";
        Html::closeForm();
    }

    /**
     * Render diff against the previous approved version (or initial file contents).
     *
     * @param int $skillId
     * @param int $versionId
     * @return void
     */
    private function renderDiffSection(int $skillId, int $versionId): void
    {
        $prev = self::getPreviousApprovedVersion($skillId, $versionId);

        echo "<table class='tab_cadre_fixe mt-3'>";
        echo "<tr><th>";
        if ($prev !== null) {
            echo sprintf(
                __('Diff vs previous approved version (#%d, commit %s)', 'skillsync'),
                (int) $prev['id'],
                self::esc(substr((string) $prev['commit_hash'], 0, 10))
            );
        } else {
            echo __('Skill contents (no previous approved version)', 'skillsync');
        }
        echo "</th></tr>";
        echo "<tr class='tab_bg_1'><td>";

        try {
            $ctx        = self::resolveDiskContext($this->fields);
            $currCommit = (string) ($this->fields['commit_hash'] ?? '');

            if ($prev !== null) {
                $diffText = GitReader::getDiff(
                    $ctx['repo_dir'],
                    (string) $prev['commit_hash'],
                    $currCommit,
                    $ctx['skill_rel_path']
                );
                if (trim($diffText) === '') {
                    echo "<p class='text-muted mb-0'>" . __('No textual differences.', 'skillsync') . "</p>";
                } else {
                    echo self::formatDiffHtml($diffText);
                }
            } else {
                $files = GitReader::readFilesAtCommit($ctx['repo_dir'], $currCommit, $ctx['skill_rel_path']);
                foreach ($files as $file) {
                    echo "<div class='mb-3'>";
                    echo "<strong><code>" . self::esc($file['path']) . "</code></strong>";
                    echo "<pre class='p-2 bg-light border rounded mt-1' style='max-height: 400px; overflow: auto;'>"
                        . self::esc($file['content']) . "</pre>";
                    echo "</div>";
                }
            }
        } catch (\Throwable $e) {
            echo "<div class='alert alert-warning mb-0'>" . self::esc($e->getMessage()) . "</div>";
        }

        echo "</td></tr>";
        echo "</table>";
    }

    /**
     * Format a unified git diff as colorized HTML.
     *
     * @param string $diffText
     * @return string
     */
    private static function formatDiffHtml(string $diffText): string
    {
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $diffText));
        $html  = "<pre class='p-2 bg-light border rounded mb-0' style='max-height: 500px; overflow: auto; font-size: 12px;'>";

        foreach ($lines as $line) {
            $escaped = self::esc($line);
            if (str_starts_with($line, '+') && !str_starts_with($line, '+++')) {
                $html .= "<span style='color: #198754; background: #e6f4ea; display: block;'>{$escaped}</span>";
            } elseif (str_starts_with($line, '-') && !str_starts_with($line, '---')) {
                $html .= "<span style='color: #dc3545; background: #fce8e6; display: block;'>{$escaped}</span>";
            } elseif (str_starts_with($line, '@@')) {
                $html .= "<span style='color: #0d6efd; display: block;'>{$escaped}</span>";
            } else {
                $html .= "<span style='display: block;'>{$escaped}</span>";
            }
        }

        $html .= "</pre>";

        return $html;
    }

    /**
     * Execute a validated status transition protected by RIGHT_APPROVE (UPDATE).
     *
     * @param int $versionId
     * @param string $targetStatus
     * @param int $approverId
     * @param string $comment
     * @return bool
     */
    private function transitionStatus(int $versionId, string $targetStatus, int $approverId, string $comment): bool
    {
        if (!Session::haveRight(Profile::RIGHT_APPROVE, UPDATE)) {
            Session::addMessageAfterRedirect(__('You do not have permission to approve or reject skill versions.', 'skillsync'), false, ERROR);
            return false;
        }

        if (!$this->getFromDB($versionId)) {
            Session::addMessageAfterRedirect(__('Skill version not found.', 'skillsync'), false, ERROR);
            return false;
        }

        $currentStatus = (string) ($this->fields['status'] ?? '');
        $allowed       = match ($targetStatus) {
            self::STATUS_APPROVED, self::STATUS_REJECTED => $currentStatus === self::STATUS_PENDING,
            self::STATUS_RETIRED                         => $currentStatus === self::STATUS_APPROVED,
            default                                      => false,
        };

        if (!$allowed) {
            Session::addMessageAfterRedirect(__('Invalid version status transition.', 'skillsync'), false, ERROR);
            return false;
        }

        if ($targetStatus === self::STATUS_APPROVED) {
            $check = self::verifyDiskHash($versionId);
            if (!$check['valid']) {
                Session::addMessageAfterRedirect(
                    sprintf(__('Approval blocked: %s', 'skillsync'), (string) ($check['error'] ?? 'hash mismatch')),
                    false,
                    ERROR
                );
                return false;
            }
        }

        $now   = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
        $input = [
            'id'                => $versionId,
            'status'            => $targetStatus,
            'users_id_approver' => $approverId,
            'approval_comment'  => $comment,
            'date_mod'          => $now,
        ];
        if ($targetStatus === self::STATUS_APPROVED) {
            $input['approved_at'] = $now;
        }

        return $this->update($input);
    }

    /**
     * Resolve local repository directory and skill subdirectory, guarding against path traversal.
     *
     * @param array<string, mixed> $versionRow
     * @return array{repo_dir: string, skill_rel_path: string, skill_abs_dir: string}
     */
    private static function resolveDiskContext(array $versionRow): array
    {
        $skillId = (int) ($versionRow['plugin_skillsync_skills_id'] ?? 0);
        $skill   = new Skill();
        if ($skillId <= 0 || !$skill->getFromDB($skillId)) {
            throw new RuntimeException('Parent skill not found.');
        }

        $repoId  = (int) ($skill->fields['plugin_skillsync_repositories_id'] ?? 0);
        $repoDir = GitReader::getRepoPath($repoId);
        $repoReal = realpath($repoDir);
        if ($repoReal === false || !is_dir($repoReal)) {
            throw new RuntimeException('Repository clone not found on disk.');
        }

        $relPath = trim((string) ($skill->fields['path'] ?? ''));
        if ($relPath === '' || $relPath === '.') {
            return [
                'repo_dir'       => $repoReal,
                'skill_rel_path' => '.',
                'skill_abs_dir'  => $repoReal,
            ];
        }

        if (str_starts_with($relPath, '/') || str_contains($relPath, '..')) {
            throw new RuntimeException('Invalid skill path.');
        }

        $absDir  = $repoReal . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relPath);
        $absReal = realpath($absDir);
        if ($absReal !== false && !str_starts_with($absReal, $repoReal . DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Skill path escapes repository directory.');
        }

        return [
            'repo_dir'       => $repoReal,
            'skill_rel_path' => $relPath,
            'skill_abs_dir'  => $absReal !== false ? $absReal : $absDir,
        ];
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
