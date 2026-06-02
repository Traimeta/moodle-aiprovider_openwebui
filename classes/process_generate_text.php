<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace aiprovider_openwebui;

use GuzzleHttp\Psr7\Request;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Class process text generation.
 *
 * @package    aiprovider_openwebui
 * @copyright  2025 Sergio Rabellino <sergio.rabellino@unito.it>
 * derived_from  Matt Porritt <matt.porritt@moodle.com> work on openai provider
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class process_generate_text extends abstract_processor {
    #[\Override]
    protected function get_system_instruction(): string {
        return $this->provider->actionconfig[$this->action::class]['settings']['systeminstruction'];
    }

    /**
     * Per-user model dispatch (Traimeta extension, not in upstream).
     *
     * Looks up provider config field `userdispatch` (a JSON map of
     * Moodle username → OWUI model id). If the calling Moodle user
     * has an entry, return their mapped model; else fall back to the
     * configured site-level model.
     *
     * Enables per-teacher RAG routing in multi-teacher Moodle:
     * teacher Alice's aicoursecreator calls land on her Workspace Model
     * (with HER Knowledge attached); teacher Bob's land on his.
     *
     * Set the dispatch map via Moodle DB (or via provision-teacher.py):
     *   UPDATE mdl_ai_providers
     *   SET    config = JSON_SET(config, '$.userdispatch',
     *                            '{"alice":"alice-rag-coach","bob":"bob-rag-coach"}')
     *   WHERE  classname LIKE '%aiprovider_openwebui%';
     *
     * Only generate_text is patched (this class). Image/explain/summarise
     * actions inherit the unmodified abstract_processor::get_model().
     */
    #[\Override]
    protected function get_model(): string {
        $userid = $this->action->get_configuration('userid');
        if ($userid) {
            $usermodel = $this->resolve_user_model((int) $userid);
            if (!empty($usermodel)) {
                return $usermodel;
            }
        }
        return parent::get_model();
    }

    /**
     * Resolve per-user model from provider config's userdispatch map.
     *
     * @param int $userid The calling Moodle user's ID.
     * @return string|null The mapped model id, or null if not configured.
     */
    private function resolve_user_model(int $userid): ?string {
        global $DB;
        $userdispatch = $this->provider->config['userdispatch'] ?? null;
        if (empty($userdispatch)) {
            return null;
        }
        $map = is_string($userdispatch) ? json_decode($userdispatch, true) : $userdispatch;
        if (!is_array($map)) {
            return null;
        }
        $username = $DB->get_field('user', 'username', ['id' => $userid]);
        if (empty($username) || !isset($map[$username])) {
            return null;
        }
        return $map[$username];
    }

    #[\Override]
    protected function create_request_object(string $userid): RequestInterface {
        // Create the user object.
        $userobj = new \stdClass();
        $userobj->role = 'user';
        $userobj->content = $this->action->get_configuration('prompttext');

        // Create the request object.
        $requestobj = new \stdClass();
        $requestobj->model = $this->get_model();
        $requestobj->user = $userid;

        // If there is a system string available, use it.
        $systeminstruction = $this->get_system_instruction();
        if (!empty($systeminstruction)) {
            $systemobj = new \stdClass();
            $systemobj->role = 'system';
            $systemobj->content = $systeminstruction;
            $requestobj->messages = [$systemobj, $userobj];
        } else {
            $requestobj->messages = [$userobj];
        }

        // Append the extra model settings.
        $modelsettings = $this->get_model_settings();
        foreach ($modelsettings as $setting => $value) {
            $requestobj->$setting = $value;
        }

        return new Request(
            method: 'POST',
            uri: '',
            headers: [
                'Content-Type' => 'application/json',
            ],
            body: json_encode($requestobj),
        );
    }

    /**
     * Handle a successful response from the external AI api.
     *
     * @param ResponseInterface $response The response object.
     * @return array The response.
     */
    protected function handle_api_success(ResponseInterface $response): array {
        $responsebody = $response->getBody();
        $bodyobj = json_decode($responsebody->getContents());

        // Cleanup thinking before returning text if any !
        $thinkclean = preg_replace('/<think>.*?<\/think>/s', '', $bodyobj->choices[0]->message->content);

        return [
            'success' => true,
            'id' => $bodyobj->id,
            'generatedcontent' => ltrim($thinkclean),
            'finishreason' => $bodyobj->choices[0]->finish_reason,
            'prompttokens' => $bodyobj->usage->prompt_tokens,
            'completiontokens' => $bodyobj->usage->completion_tokens,
            'model' => $bodyobj->model ?? $this->get_model(), // Fallback to config model.
        ];
    }
}
