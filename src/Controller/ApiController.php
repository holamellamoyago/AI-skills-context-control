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

namespace GlpiPlugin\Skillsync\Controller;

use Config;
use Glpi\Controller\AbstractController;
use Glpi\Http\Firewall;
use Glpi\Security\Attribute\SecurityStrategy;
use GlpiPlugin\Skillsync\Assignment;
use GlpiPlugin\Skillsync\Skill;
use GlpiPlugin\Skillsync\SkillVersion;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use User;

/**
 * Stateless Bearer-token API controller for the Skill Sync CLI.
 */
final class ApiController extends AbstractController
{
    private const INSTALLS_TABLE = 'glpi_plugin_skillsync_installs';

    /**
     * Return the JSON manifest of approved skills assigned to the authenticated user.
     */
    #[Route('/api/my-skills', name: 'api_my_skills', methods: ['GET'])]
    #[SecurityStrategy(Firewall::STRATEGY_NO_CHECK)]
    public function mySkills(Request $request): JsonResponse
    {
        $auth = $this->authenticateUser($request);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        $userId         = (int) $auth->getID();
        $resolvedSkills = Assignment::resolveSkillsForUser($userId);

        $skillsPayload = [];
        foreach ($resolvedSkills as $skill) {
            $skillId     = (int) $skill['id'];
            $version     = $skill['version'];
            $versionId   = (int) $version['id'];
            $approvedAt  = (string) ($version['approved_at'] ?? '');
            $approvedIso = $approvedAt !== '' ? gmdate('c', (int) strtotime($approvedAt)) : '';

            $skillsPayload[] = [
                'id'          => $skillId,
                'name'        => (string) $skill['name'],
                'slug'        => (string) $skill['slug'],
                'description' => (string) $skill['description'],
                'mandatory'   => (bool) $skill['mandatory'],
                'version'     => [
                    'id'           => $versionId,
                    'label'        => (string) $version['label'],
                    'commit_hash'  => (string) $version['commit_hash'],
                    'content_hash' => (string) $version['content_hash'],
                    'approved_at'  => $approvedIso,
                ],
                'download_url' => sprintf(
                    '/plugins/skillsync/api/skills/%d/download?version_id=%d',
                    $skillId,
                    $versionId
                ),
            ];
        }

        return new JsonResponse([
            'schema_version' => 1,
            'generated_at'   => gmdate('c'),
            'user'           => [
                'id'   => $userId,
                'name' => (string) ($auth->fields['name'] ?? ''),
            ],
            'skills'         => $skillsPayload,
        ], Response::HTTP_OK);
    }

    /**
     * Download the verified files of the latest approved version of an assigned skill.
     */
    #[Route(
        '/api/skills/{skillId}/download',
        name: 'api_skill_download',
        requirements: ['skillId' => '\d+'],
        methods: ['GET']
    )]
    #[SecurityStrategy(Firewall::STRATEGY_NO_CHECK)]
    public function downloadSkill(Request $request, int $skillId): JsonResponse
    {
        $auth = $this->authenticateUser($request);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        $skill = new Skill();
        if (
            !$skill->getFromDB($skillId)
            || (int) ($skill->fields['is_active'] ?? 0) !== 1
            || (int) ($skill->fields['is_deleted'] ?? 0) !== 0
        ) {
            return $this->jsonError('Skill not found.', Response::HTTP_NOT_FOUND);
        }

        $userId   = (int) $auth->getID();
        $resolved = Assignment::resolveSkillForUser($userId, $skillId);

        if ($resolved === null) {
            if (SkillVersion::getLatestApprovedForSkill($skillId) === null) {
                return $this->jsonError('No approved version available for this skill.', Response::HTTP_NOT_FOUND);
            }

            return $this->jsonError('Skill is not assigned to this user.', Response::HTTP_FORBIDDEN);
        }

        $versionId          = (int) $resolved['version']['id'];
        $requestedVersionId = $request->query->getInt('version_id', 0);
        if ($requestedVersionId > 0 && $requestedVersionId !== $versionId) {
            return $this->jsonError(
                'Requested version is not the latest approved version.',
                Response::HTTP_NOT_FOUND
            );
        }

        $verification = SkillVersion::verifyDiskHash($versionId);
        if (!$verification['valid']) {
            return $this->jsonError(
                $verification['error'] ?? 'Content hash verification failed.',
                Response::HTTP_CONFLICT
            );
        }

        $filesPayload = [];
        foreach ($verification['files'] as $file) {
            $filesPayload[] = [
                'path'           => $file['path'],
                'sha256'         => $file['sha256'],
                'content_base64' => base64_encode($file['content']),
            ];
        }

        return new JsonResponse([
            'skill_id'     => $skillId,
            'slug'         => (string) $resolved['slug'],
            'version_id'   => $versionId,
            'commit_hash'  => (string) $resolved['version']['commit_hash'],
            'content_hash' => (string) $resolved['version']['content_hash'],
            'files'        => $filesPayload,
        ], Response::HTTP_OK);
    }

    /**
     * Record or update a skill installation/sync event for the authenticated user.
     */
    #[Route('/api/installs', name: 'api_installs', methods: ['POST'])]
    #[SecurityStrategy(Firewall::STRATEGY_NO_CHECK)]
    public function recordInstall(Request $request): JsonResponse
    {
        global $DB;

        $auth = $this->authenticateUser($request);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        $payload = json_decode((string) $request->getContent(), true);
        if (!is_array($payload)) {
            return $this->jsonError('Invalid JSON payload.', Response::HTTP_BAD_REQUEST);
        }

        $skillId   = (int) ($payload['skill_id'] ?? 0);
        $versionId = (int) ($payload['version_id'] ?? 0);
        if ($skillId <= 0 || $versionId <= 0) {
            return $this->jsonError('skill_id and version_id must be positive integers.', Response::HTTP_BAD_REQUEST);
        }

        $rawSource = strtolower(trim((string) ($payload['source'] ?? 'cli')));
        $source    = preg_match('/^[a-z0-9_-]{1,32}$/', $rawSource) === 1 ? $rawSource : 'cli';

        $userId   = (int) $auth->getID();
        $resolved = Assignment::resolveSkillForUser($userId, $skillId);
        if ($resolved === null) {
            return $this->jsonError('Skill is not assigned to this user or has no approved version.', Response::HTTP_FORBIDDEN);
        }

        $version = new SkillVersion();
        if (
            !$version->getFromDB($versionId)
            || (int) ($version->fields['plugin_skillsync_skills_id'] ?? 0) !== $skillId
            || (string) ($version->fields['status'] ?? '') !== SkillVersion::STATUS_APPROVED
        ) {
            return $this->jsonError('Skill version is not valid or not approved.', Response::HTTP_BAD_REQUEST);
        }

        $now         = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
        $commitHash  = (string) ($version->fields['commit_hash'] ?? '');
        $contentHash = (string) ($version->fields['content_hash'] ?? '');

        $existing = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => self::INSTALLS_TABLE,
            'WHERE'  => [
                'users_id'                   => $userId,
                'plugin_skillsync_skills_id' => $skillId,
            ],
            'LIMIT'  => 1,
        ])->current();

        if ($existing) {
            $DB->update(self::INSTALLS_TABLE, [
                'plugin_skillsync_skillversions_id' => $versionId,
                'commit_hash'                       => $commitHash,
                'content_hash'                      => $contentHash,
                'source'                            => $source,
                'last_seen_at'                      => $now,
            ], [
                'id' => (int) $existing['id'],
            ]);
        } else {
            $DB->insert(self::INSTALLS_TABLE, [
                'users_id'                          => $userId,
                'plugin_skillsync_skills_id'        => $skillId,
                'plugin_skillsync_skillversions_id' => $versionId,
                'commit_hash'                       => $commitHash,
                'content_hash'                      => $contentHash,
                'source'                            => $source,
                'installed_at'                      => $now,
                'last_seen_at'                      => $now,
            ]);
        }

        return new JsonResponse([
            'status'       => 'ok',
            'skill_id'     => $skillId,
            'version_id'   => $versionId,
            'source'       => $source,
            'last_seen_at' => gmdate('c', (int) strtotime($now)),
        ], Response::HTTP_OK);
    }

    /**
     * Validate the Authorization: Bearer <api_token> header and return the active User or a 401 response.
     */
    private function authenticateUser(Request $request): User|JsonResponse
    {
        $authHeader = trim((string) $request->headers->get('Authorization', ''));
        if ($authHeader === '' || preg_match('/^Bearer\s+(\S+)$/i', $authHeader, $matches) !== 1) {
            return $this->jsonError('Missing or invalid Authorization Bearer token.', Response::HTTP_UNAUTHORIZED);
        }

        $token = $matches[1];
        $user  = new User();
        if (!$user->getFromDBbyToken($token, 'api_token')) {
            return $this->jsonError('Invalid API token.', Response::HTTP_UNAUTHORIZED);
        }

        if (
            (int) ($user->fields['is_active'] ?? 0) !== 1
            || (int) ($user->fields['is_deleted'] ?? 0) !== 0
        ) {
            return $this->jsonError('User account is inactive or deleted.', Response::HTTP_UNAUTHORIZED);
        }

        $config  = Config::getConfigurationValues('plugin:skillsync', ['api_token_ttl_days']);
        $ttlDays = (int) ($config['api_token_ttl_days'] ?? 0);
        if ($ttlDays > 0) {
            $tokenDate = trim((string) ($user->fields['api_token_date'] ?? ''));
            $issuedAt  = $tokenDate !== '' ? strtotime($tokenDate) : false;
            if ($issuedAt === false || ($issuedAt + ($ttlDays * 86400)) < time()) {
                return $this->jsonError('API token has expired.', Response::HTTP_UNAUTHORIZED);
            }
        }

        return $user;
    }

    /**
     * Build a standardized JSON error response.
     */
    private function jsonError(string $message, int $status): JsonResponse
    {
        return new JsonResponse(['error' => $message], $status);
    }
}
