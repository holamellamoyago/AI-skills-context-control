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

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * Clones/updates external Git repositories without a shell and scans skills.
 */
class GitReader
{
    public const STATUS_PENDING = 'pending';

    /**
     * Base directory under GLPI_VAR_DIR where repository clones are stored.
     *
     * @return string
     */
    public static function getReposBaseDir(): string
    {
        $varDir = defined('GLPI_VAR_DIR') ? (string) GLPI_VAR_DIR : (GLPI_ROOT . '/files');

        return rtrim($varDir, '/\\') . '/_plugins/skillsync/repos';
    }

    /**
     * Local clone path for a given repository ID.
     *
     * @param int $repoId
     * @return string
     */
    public static function getRepoPath(int $repoId): string
    {
        return self::getReposBaseDir() . '/' . $repoId;
    }

    /**
     * Clone or update a repository, scan its skills, and create pending versions.
     *
     * @param Repository $repo
     * @return array{success: bool, commit: ?string, skills_found: int, versions_created: int, error: ?string}
     */
    public static function syncRepository(Repository $repo): array
    {
        global $DB;

        $repoId = (int) $repo->getID();
        if ($repoId <= 0) {
            return [
                'success'          => false,
                'commit'           => null,
                'skills_found'     => 0,
                'versions_created' => 0,
                'error'            => 'Invalid repository ID.',
            ];
        }

        $url      = trim((string) ($repo->fields['url'] ?? ''));
        $branch   = trim((string) ($repo->fields['branch'] ?? '')) ?: 'main';
        $authType = (string) ($repo->fields['auth_type'] ?? Repository::AUTH_NONE);
        $secret   = $repo->getDecryptedSecret();

        try {
            self::validateRemoteParams($url, $branch);

            $baseDir = self::getReposBaseDir();
            if (!is_dir($baseDir) && !mkdir($baseDir, 0750, true) && !is_dir($baseDir)) {
                throw new RuntimeException('Unable to create repository storage directory.');
            }

            $repoDir = self::getRepoPath($repoId);
            if (!is_dir($repoDir . '/.git')) {
                if (is_dir($repoDir)) {
                    self::removeDirectory($repoDir);
                }
                self::runGit(
                    ['clone', '--branch', $branch, '--single-branch', '--', $url, $repoDir],
                    $authType,
                    $secret
                );
            } else {
                self::runGit(
                    ['-C', $repoDir, 'fetch', '--prune', 'origin', '--', $branch],
                    $authType,
                    $secret
                );
                self::runGit(
                    ['-C', $repoDir, 'checkout', '-B', $branch, 'FETCH_HEAD'],
                    Repository::AUTH_NONE,
                    ''
                );
                self::runGit(
                    ['-C', $repoDir, 'reset', '--hard', 'FETCH_HEAD'],
                    Repository::AUTH_NONE,
                    ''
                );
            }

            $headResult = self::runGit(
                ['-C', $repoDir, 'rev-parse', 'HEAD'],
                Repository::AUTH_NONE,
                ''
            );
            $commitHash = trim($headResult['stdout']);
            if ($commitHash === '') {
                throw new RuntimeException('Unable to resolve HEAD commit hash.');
            }

            $discovered = self::scanDirectory($repoDir, (string) ($repo->fields['name'] ?? 'skill'));
            $now        = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');

            $entitiesId  = (int) ($repo->fields['entities_id'] ?? 0);
            $isRecursive = (int) ($repo->fields['is_recursive'] ?? 0);

            $seenPaths       = [];
            $versionsCreated = 0;

            foreach ($discovered as $item) {
                $seenPaths[] = $item['path'];

                $skillId = self::upsertSkill(
                    $repoId,
                    $entitiesId,
                    $isRecursive,
                    $item,
                    $now
                );

                if (self::createPendingVersionIfChanged($skillId, $commitHash, $item, $now)) {
                    $versionsCreated++;
                }
            }

            self::deactivateMissingSkills($repoId, $seenPaths, $now);

            $DB->update(Repository::getTable(), [
                'last_sync_at' => $now,
                'last_commit'  => $commitHash,
                'last_error'   => null,
                'date_mod'     => $now,
            ], [
                'id' => $repoId,
            ]);

            return [
                'success'          => true,
                'commit'           => $commitHash,
                'skills_found'     => count($discovered),
                'versions_created' => $versionsCreated,
                'error'            => null,
            ];
        } catch (\Throwable $e) {
            $safeError = self::sanitizeMessage($e->getMessage(), $secret);
            $now       = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');

            $DB->update(Repository::getTable(), [
                'last_sync_at' => $now,
                'last_error'   => $safeError,
                'date_mod'     => $now,
            ], [
                'id' => $repoId,
            ]);

            return [
                'success'          => false,
                'commit'           => null,
                'skills_found'     => 0,
                'versions_created' => 0,
                'error'            => $safeError,
            ];
        }
    }

    /**
     * Scan a checked-out repository directory for folders containing SKILL.md.
     *
     * @param string $repoDir
     * @param string $fallbackName
     * @return array<int, array{path: string, slug: string, name: string, description: string, version_label: ?string, content_hash: string}>
     */
    public static function scanDirectory(string $repoDir, string $fallbackName = 'skill'): array
    {
        $repoReal = realpath($repoDir);
        if ($repoReal === false || !is_dir($repoReal)) {
            throw new RuntimeException('Repository directory does not exist.');
        }

        $skillDirs = [];
        self::collectSkillDirs($repoReal, '', $skillDirs);
        usort($skillDirs, 'strcmp');

        $results = [];
        foreach ($skillDirs as $relPath) {
            $absDir   = $relPath === '.' ? $repoReal : ($repoReal . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relPath));
            $skillMd  = $absDir . DIRECTORY_SEPARATOR . 'SKILL.md';
            $markdown = file_get_contents($skillMd);
            if ($markdown === false) {
                continue;
            }

            $meta     = self::parseSkillFrontmatter($markdown);
            $baseName = $relPath === '.' ? $fallbackName : basename($relPath);
            $name     = $meta['name'] !== '' ? $meta['name'] : $baseName;

            $results[] = [
                'path'          => $relPath,
                'slug'          => self::normalizeSlug($baseName),
                'name'          => $name,
                'description'   => $meta['description'],
                'version_label' => $meta['version_label'],
                'content_hash'  => self::computeContentHash($absDir),
            ];
        }

        return $results;
    }

    /**
     * Compute the deterministic SHA-256 content hash of a skill directory.
     *
     * Regular files (excluding .git and symlinks) are sorted lexicographically by
     * relative path with '/' separators and hashed as:
     * "<rel_path>\0<size_bytes>\0<content>\n".
     *
     * @param string $skillDir
     * @return string
     */
    public static function computeContentHash(string $skillDir): string
    {
        $files = self::readRegularFilesFromDir($skillDir);

        return self::computeContentHashFromFiles($files);
    }

    /**
     * Read all regular files (excluding .git and symlinks) from a skill directory,
     * sorted lexicographically by relative path.
     *
     * @param string $skillDir
     * @return array<int, array{path: string, content: string, sha256: string}>
     */
    public static function readRegularFilesFromDir(string $skillDir): array
    {
        $files = [];
        self::collectRegularFiles($skillDir, '', $files);
        usort($files, 'strcmp');

        $result = [];
        foreach ($files as $relPath) {
            $absPath = $skillDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relPath);
            $content = file_get_contents($absPath);
            if ($content === false) {
                throw new RuntimeException('Unable to read skill file: ' . $relPath);
            }
            $result[] = [
                'path'    => $relPath,
                'content' => $content,
                'sha256'  => hash('sha256', $content),
            ];
        }

        return $result;
    }

    /**
     * Compute deterministic SHA-256 content hash from an ordered list of file entries.
     *
     * @param array<int, array{path: string, content: string}> $files
     * @return string
     */
    public static function computeContentHashFromFiles(array $files): string
    {
        usort($files, static fn(array $a, array $b): int => strcmp($a['path'], $b['path']));

        $ctx = hash_init('sha256');
        foreach ($files as $file) {
            $size = strlen($file['content']);
            hash_update($ctx, $file['path'] . "\0" . $size . "\0" . $file['content'] . "\n");
        }

        return hash_final($ctx);
    }

    /**
     * Resolve the current HEAD commit hash of a local repository clone.
     *
     * @param string $repoDir
     * @return string
     */
    public static function getHeadCommit(string $repoDir): string
    {
        if (!is_dir($repoDir . '/.git')) {
            throw new RuntimeException('Repository clone does not exist on disk.');
        }

        $res = self::runGit(['-C', $repoDir, 'rev-parse', 'HEAD'], Repository::AUTH_NONE, '');

        return trim($res['stdout']);
    }

    /**
     * Read regular files for a skill directory at a specific commit from git object storage.
     *
     * @param string $repoDir
     * @param string $commitHash
     * @param string $skillRelPath
     * @return array<int, array{path: string, content: string, sha256: string}>
     */
    public static function readFilesAtCommit(string $repoDir, string $commitHash, string $skillRelPath): array
    {
        if (!is_dir($repoDir . '/.git')) {
            throw new RuntimeException('Repository clone does not exist on disk.');
        }
        if (!preg_match('/\A[0-9a-f]{40}\z/i', $commitHash)) {
            throw new RuntimeException('Invalid commit hash.');
        }

        $args = ['-C', $repoDir, 'ls-tree', '-r', '-z', '--full-tree', $commitHash];
        if ($skillRelPath !== '' && $skillRelPath !== '.') {
            if (str_starts_with($skillRelPath, '-') || str_contains($skillRelPath, '..')) {
                throw new RuntimeException('Invalid skill path.');
            }
            $args[] = '--';
            $args[] = $skillRelPath;
        }

        $treeRes = self::runGit($args, Repository::AUTH_NONE, '');
        $entries = explode("\0", $treeRes['stdout']);
        $prefix  = ($skillRelPath !== '' && $skillRelPath !== '.') ? rtrim($skillRelPath, '/') . '/' : '';
        $files   = [];

        foreach ($entries as $entry) {
            if ($entry === '') {
                continue;
            }
            $tabPos = strpos($entry, "\t");
            if ($tabPos === false) {
                continue;
            }
            $meta = substr($entry, 0, $tabPos);
            $path = substr($entry, $tabPos + 1);
            $parts = explode(' ', $meta);
            if (count($parts) < 3) {
                continue;
            }
            [$mode, $type, $oid] = $parts;
            // Skip symlinks (120000) and non-blobs to match collectRegularFiles().
            if ($type !== 'blob' || $mode === '120000') {
                continue;
            }

            $relPath = $prefix !== '' && str_starts_with($path, $prefix)
                ? substr($path, strlen($prefix))
                : $path;

            if ($relPath === '' || str_starts_with($relPath, '.git/') || $relPath === '.git') {
                continue;
            }

            $blobRes = self::runGit(['-C', $repoDir, 'cat-file', 'blob', $oid], Repository::AUTH_NONE, '');
            $content = $blobRes['stdout'];
            $files[] = [
                'path'    => $relPath,
                'content' => $content,
                'sha256'  => hash('sha256', $content),
            ];
        }

        usort($files, static fn(array $a, array $b): int => strcmp($a['path'], $b['path']));

        return $files;
    }

    /**
     * Compute a unified git diff for a skill path between two commits.
     *
     * @param string $repoDir
     * @param string $fromCommit
     * @param string $toCommit
     * @param string $skillRelPath
     * @return string
     */
    public static function getDiff(string $repoDir, string $fromCommit, string $toCommit, string $skillRelPath): string
    {
        if (!is_dir($repoDir . '/.git')) {
            return '';
        }
        if (
            !preg_match('/\A[0-9a-f]{40}\z/i', $fromCommit)
            || !preg_match('/\A[0-9a-f]{40}\z/i', $toCommit)
        ) {
            return '';
        }

        $args = ['-C', $repoDir, 'diff', '--no-color', $fromCommit, $toCommit];
        if ($skillRelPath !== '' && $skillRelPath !== '.') {
            if (str_starts_with($skillRelPath, '-') || str_contains($skillRelPath, '..')) {
                return '';
            }
            $args[] = '--';
            $args[] = $skillRelPath;
        }

        $res = self::runGit($args, Repository::AUTH_NONE, '');

        return $res['stdout'];
    }

    /**
     * Parse YAML frontmatter (name, description, version) from SKILL.md content.
     *
     * @param string $markdown
     * @return array{name: string, description: string, version_label: ?string}
     */
    public static function parseSkillFrontmatter(string $markdown): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $markdown);
        $result     = [
            'name'          => '',
            'description'   => '',
            'version_label' => null,
        ];

        if (!preg_match('/\A---\n(.*?)\n---(?:\n|\z)/s', $normalized, $matches)) {
            return $result;
        }

        $lines = explode("\n", $matches[1]);
        $count = count($lines);
        $i     = 0;

        while ($i < $count) {
            $line = $lines[$i];
            if (trim($line) === '' || str_starts_with(ltrim($line), '#')) {
                $i++;
                continue;
            }

            if (!preg_match('/^([A-Za-z0-9_-]+)\s*:\s*(.*)$/', $line, $kv)) {
                $i++;
                continue;
            }

            $key   = strtolower($kv[1]);
            $value = trim($kv[2]);

            if ($value === '|' || $value === '>' || $value === '|-' || $value === '>-') {
                $fold       = str_starts_with($value, '>');
                $blockLines = [];
                $baseIndent = null;
                $i++;
                while ($i < $count) {
                    $subLine = $lines[$i];
                    if (trim($subLine) === '') {
                        $blockLines[] = '';
                        $i++;
                        continue;
                    }
                    if (!preg_match('/^(\s+)(.*)$/', $subLine, $ind)) {
                        break;
                    }
                    if ($baseIndent === null) {
                        $baseIndent = strlen($ind[1]);
                    }
                    $blockLines[] = substr($subLine, $baseIndent);
                    $i++;
                }
                $parsed = $fold ? trim(implode(' ', array_map('trim', $blockLines))) : trim(implode("\n", $blockLines));
            } else {
                $parsed = self::unquoteYamlScalar($value);
                $i++;
            }

            if ($key === 'name') {
                $result['name'] = $parsed;
            } elseif ($key === 'description') {
                $result['description'] = $parsed;
            } elseif ($key === 'version' && $parsed !== '') {
                $result['version_label'] = substr($parsed, 0, 64);
            }
        }

        return $result;
    }

    /**
     * Normalize a folder name into a CLI-safe slug ([a-z0-9_-]+).
     *
     * @param string $raw
     * @return string
     */
    public static function normalizeSlug(string $raw): string
    {
        $slug = strtolower(trim($raw));
        $slug = (string) preg_replace('/[^a-z0-9_-]+/', '-', $slug);
        $slug = trim($slug, '-_');

        return $slug !== '' ? substr($slug, 0, 255) : 'skill';
    }

    /**
     * Validate repository URL and branch before passing to git.
     *
     * @param string $url
     * @param string $branch
     * @return void
     */
    private static function validateRemoteParams(string $url, string $branch): void
    {
        if ($url === '' || str_starts_with($url, '-')) {
            throw new RuntimeException('Invalid repository URL.');
        }

        if ($branch === '' || str_starts_with($branch, '-')) {
            throw new RuntimeException('Invalid repository branch.');
        }
    }

    /**
     * Execute git directly via proc_open (array form, no shell).
     *
     * @param array<int, string> $args
     * @param string $authType
     * @param string $secret
     * @return array{stdout: string, stderr: string}
     */
    private static function runGit(array $args, string $authType, string $secret): array
    {
        $env = [
            'PATH'                => getenv('PATH') ?: '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
            'HOME'                => getenv('HOME') ?: sys_get_temp_dir(),
            'LANG'                => 'C.UTF-8',
            'LC_ALL'              => 'C.UTF-8',
            'GIT_TERMINAL_PROMPT' => '0',
        ];

        $sshKeyTmpFile = null;

        try {
            if ($authType === Repository::AUTH_TOKEN && $secret !== '') {
                $env['GIT_CONFIG_COUNT']   = '1';
                $env['GIT_CONFIG_KEY_0']   = 'http.extraHeader';
                $env['GIT_CONFIG_VALUE_0'] = 'Authorization: Basic ' . base64_encode('x-access-token:' . $secret);
            } elseif ($authType === Repository::AUTH_SSH_KEY && $secret !== '') {
                $sshKeyTmpFile = tempnam(sys_get_temp_dir(), 'skillsync_ssh_');
                if ($sshKeyTmpFile === false) {
                    throw new RuntimeException('Unable to allocate temporary SSH key.');
                }
                chmod($sshKeyTmpFile, 0600);
                file_put_contents($sshKeyTmpFile, rtrim($secret, "\r\n") . "\n");
                $env['GIT_SSH_COMMAND'] = sprintf(
                    'ssh -i %s -o IdentitiesOnly=yes -o StrictHostKeyChecking=accept-new -o BatchMode=yes',
                    escapeshellarg($sshKeyTmpFile)
                );
            }

            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];

            $command = array_merge(['git'], $args);
            $process = proc_open($command, $descriptors, $pipes, null, $env);

            if (!is_resource($process)) {
                throw new RuntimeException('Failed to start git process.');
            }

            fclose($pipes[0]);
            $stdout = (string) stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);

            $exitCode = proc_close($process);
            if ($exitCode !== 0) {
                $message = trim($stderr) !== '' ? trim($stderr) : trim($stdout);
                throw new RuntimeException(
                    self::sanitizeMessage($message !== '' ? $message : 'Git command failed with exit code ' . $exitCode, $secret)
                );
            }

            return [
                'stdout' => $stdout,
                'stderr' => $stderr,
            ];
        } finally {
            if ($sshKeyTmpFile !== null && is_file($sshKeyTmpFile)) {
                @unlink($sshKeyTmpFile);
            }
        }
    }

    /**
     * Strip any secret material from error messages before storing or logging.
     *
     * @param string $message
     * @param string $secret
     * @return string
     */
    private static function sanitizeMessage(string $message, string $secret): string
    {
        if ($secret === '') {
            return $message;
        }

        $encoded = base64_encode('x-access-token:' . $secret);

        return str_replace([$secret, $encoded], ['***', '***'], $message);
    }

    /**
     * Recursively collect relative paths of directories containing a regular SKILL.md file.
     *
     * @param string $baseDir
     * @param string $relPrefix
     * @param array<int, string> $skillDirs
     * @return void
     */
    private static function collectSkillDirs(string $baseDir, string $relPrefix, array &$skillDirs): void
    {
        $currentDir = $relPrefix === '' ? $baseDir : ($baseDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relPrefix));
        $entries    = scandir($currentDir);
        if ($entries === false) {
            return;
        }

        $skillFile = $currentDir . DIRECTORY_SEPARATOR . 'SKILL.md';
        if (is_file($skillFile) && !is_link($skillFile)) {
            $skillDirs[] = $relPrefix === '' ? '.' : $relPrefix;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || $entry === '.git') {
                continue;
            }
            $childAbs = $currentDir . DIRECTORY_SEPARATOR . $entry;
            if (is_link($childAbs) || !is_dir($childAbs)) {
                continue;
            }
            $childRel = $relPrefix === '' ? $entry : ($relPrefix . '/' . $entry);
            self::collectSkillDirs($baseDir, $childRel, $skillDirs);
        }
    }

    /**
     * Recursively collect relative paths of regular files (excluding .git and symlinks).
     *
     * @param string $baseDir
     * @param string $relPrefix
     * @param array<int, string> $files
     * @return void
     */
    private static function collectRegularFiles(string $baseDir, string $relPrefix, array &$files): void
    {
        $currentDir = $relPrefix === '' ? $baseDir : ($baseDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relPrefix));
        $entries    = scandir($currentDir);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || $entry === '.git') {
                continue;
            }
            $childAbs = $currentDir . DIRECTORY_SEPARATOR . $entry;
            if (is_link($childAbs)) {
                continue;
            }
            $childRel = $relPrefix === '' ? $entry : ($relPrefix . '/' . $entry);
            if (is_dir($childAbs)) {
                self::collectRegularFiles($baseDir, $childRel, $files);
            } elseif (is_file($childAbs)) {
                $files[] = $childRel;
            }
        }
    }

    /**
     * Insert or update a skill row in glpi_plugin_skillsync_skills.
     *
     * @param int $repoId
     * @param int $entitiesId
     * @param int $isRecursive
     * @param array{path: string, slug: string, name: string, description: string, version_label: ?string, content_hash: string} $item
     * @param string $now
     * @return int
     */
    private static function upsertSkill(
        int $repoId,
        int $entitiesId,
        int $isRecursive,
        array $item,
        string $now
    ): int {
        global $DB;

        $table    = Skill::getTable();
        $existing = $DB->request([
            'FROM'  => $table,
            'WHERE' => [
                'plugin_skillsync_repositories_id' => $repoId,
                'path'                             => $item['path'],
            ],
            'LIMIT' => 1,
        ])->current();

        if ($existing !== null) {
            $skillId = (int) $existing['id'];
            $updates = [];

            if ($existing['name'] !== $item['name']) {
                $updates['name'] = $item['name'];
            }
            if ($existing['slug'] !== $item['slug']) {
                $updates['slug'] = $item['slug'];
            }
            if ((string) ($existing['description'] ?? '') !== $item['description']) {
                $updates['description'] = $item['description'];
            }
            if ((int) $existing['is_active'] !== 1) {
                $updates['is_active'] = 1;
            }
            if ((int) $existing['is_deleted'] !== 0) {
                $updates['is_deleted'] = 0;
            }
            if ((int) $existing['entities_id'] !== $entitiesId) {
                $updates['entities_id'] = $entitiesId;
            }
            if ((int) $existing['is_recursive'] !== $isRecursive) {
                $updates['is_recursive'] = $isRecursive;
            }

            if ($updates !== []) {
                $updates['date_mod'] = $now;
                $DB->update($table, $updates, ['id' => $skillId]);
            }

            return $skillId;
        }

        $DB->insert($table, [
            'plugin_skillsync_repositories_id' => $repoId,
            'entities_id'                      => $entitiesId,
            'is_recursive'                     => $isRecursive,
            'name'                             => $item['name'],
            'slug'                             => $item['slug'],
            'path'                             => $item['path'],
            'description'                      => $item['description'],
            'is_active'                        => 1,
            'is_deleted'                       => 0,
            'date_creation'                    => $now,
            'date_mod'                         => $now,
        ]);

        return (int) $DB->insertId();
    }

    /**
     * Create a pending version if this commit+hash is new and content changed since latest version.
     *
     * @param int $skillId
     * @param string $commitHash
     * @param array{path: string, slug: string, name: string, description: string, version_label: ?string, content_hash: string} $item
     * @param string $now
     * @return bool
     */
    private static function createPendingVersionIfChanged(
        int $skillId,
        string $commitHash,
        array $item,
        string $now
    ): bool {
        global $DB;

        $table = 'glpi_plugin_skillsync_skillversions';

        $exact = $DB->request([
            'FROM'  => $table,
            'WHERE' => [
                'plugin_skillsync_skills_id' => $skillId,
                'commit_hash'                => $commitHash,
                'content_hash'               => $item['content_hash'],
            ],
            'LIMIT' => 1,
        ])->current();

        if ($exact !== null) {
            return false;
        }

        $latest = $DB->request([
            'FROM'  => $table,
            'WHERE' => [
                'plugin_skillsync_skills_id' => $skillId,
            ],
            'ORDER' => ['id DESC'],
            'LIMIT' => 1,
        ])->current();

        if ($latest !== null && $latest['content_hash'] === $item['content_hash']) {
            return false;
        }

        $DB->insert($table, [
            'plugin_skillsync_skills_id' => $skillId,
            'commit_hash'                => $commitHash,
            'version_label'              => $item['version_label'],
            'content_hash'               => $item['content_hash'],
            'status'                     => self::STATUS_PENDING,
            'users_id_approver'          => 0,
            'approved_at'                => null,
            'approval_comment'           => null,
            'date_creation'              => $now,
            'date_mod'                   => $now,
        ]);

        return true;
    }

    /**
     * Mark skills that disappeared from the repository branch as inactive.
     *
     * @param int $repoId
     * @param array<int, string> $seenPaths
     * @param string $now
     * @return void
     */
    private static function deactivateMissingSkills(int $repoId, array $seenPaths, string $now): void
    {
        global $DB;

        $where = [
            'plugin_skillsync_repositories_id' => $repoId,
            'is_active'                        => 1,
        ];
        if ($seenPaths !== []) {
            $where[] = ['NOT' => ['path' => $seenPaths]];
        }

        $DB->update(Skill::getTable(), [
            'is_active' => 0,
            'date_mod'  => $now,
        ], $where);
    }

    /**
     * Strip matching single or double quotes from a YAML scalar.
     *
     * @param string $value
     * @return string
     */
    private static function unquoteYamlScalar(string $value): string
    {
        $len = strlen($value);
        if ($len >= 2) {
            if (($value[0] === '"' && $value[$len - 1] === '"') || ($value[0] === "'" && $value[$len - 1] === "'")) {
                return substr($value, 1, -1);
            }
        }

        return $value;
    }

    /**
     * Recursively remove a directory (used when cleaning up an incomplete clone directory).
     *
     * @param string $dir
     * @return void
     */
    private static function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        /** @var SplFileInfo $fileInfo */
        foreach ($iterator as $fileInfo) {
            if ($fileInfo->isDir() && !$fileInfo->isLink()) {
                @rmdir($fileInfo->getPathname());
            } else {
                @unlink($fileInfo->getPathname());
            }
        }

        @rmdir($dir);
    }
}
