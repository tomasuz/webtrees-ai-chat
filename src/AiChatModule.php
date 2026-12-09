<?php

/**
 * webtrees AI chat
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

declare(strict_types=1);

namespace Tomasuz\WebtreesAiChat;

use Aura\Router\Route;
use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\Contracts\UserInterface;
use Fisharebest\Webtrees\FlashMessages;
use Fisharebest\Webtrees\Http\RequestHandlers\IndividualPage;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Log;
use Fisharebest\Webtrees\Menu;
use Fisharebest\Webtrees\Module\AbstractModule;
use Fisharebest\Webtrees\Module\ModuleConfigInterface;
use Fisharebest\Webtrees\Module\ModuleConfigTrait;
use Fisharebest\Webtrees\Module\ModuleCustomInterface;
use Fisharebest\Webtrees\Module\ModuleCustomTrait;
use Fisharebest\Webtrees\Module\ModuleGlobalInterface;
use Fisharebest\Webtrees\Module\ModuleGlobalTrait;
use Fisharebest\Webtrees\Module\ModuleMenuInterface;
use Fisharebest\Webtrees\Module\ModuleMenuTrait;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\RelationshipService;
use Fisharebest\Webtrees\Services\SearchService;
use Fisharebest\Webtrees\Services\TreeService;
use Fisharebest\Webtrees\Session;
use Fisharebest\Webtrees\Tree;
use Fisharebest\Webtrees\Validator;
use Fisharebest\Webtrees\View;
use JsonException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

use function array_filter;
use function array_key_exists;
use function array_slice;
use function ceil;
use function date;
use function e;
use function end;
use function filter_var;
use function html_entity_decode;
use function implode;
use function in_array;
use function is_array;
use function is_file;
use function is_string;
use function json_decode;
use function json_encode;
use function max;
use function mb_substr;
use function microtime;
use function min;
use function preg_replace;
use function preg_match;
use function redirect;
use function response;
use function round;
use function route;
use function strip_tags;
use function trim;
use function view;

final class AiChatModule extends AbstractModule implements ModuleCustomInterface, ModuleMenuInterface, ModuleConfigInterface, ModuleGlobalInterface
{
    use ModuleCustomTrait;
    use ModuleMenuTrait;
    use ModuleConfigTrait;
    use ModuleGlobalTrait;

    public const string VERSION = '0.2.0';

    // How many previous messages (questions and answers) are sent to the model.
    private const int MAX_HISTORY = 20;

    private const int MAX_MESSAGE_LENGTH = 4000;

    // Entries per page in the conversation log.
    private const int LOG_PAGE_SIZE = 50;

    private const array DEFAULTS = [
        'base_url'     => 'http://127.0.0.1:8181/v1',
        'model'        => '',
        'api_key'      => '',
        'max_tokens'   => '4096',
        'temperature'  => '0.3',
        'max_rounds'   => '8',
        'timeout'      => '300',
        'thinking'     => 'on',
        'extra_prompt' => '',
        // Save questions and answers in the database.
        'log_enabled'        => '1',
        // Delete saved entries older than this (0 = keep).
        'log_retention_days' => '0',
    ];

    // By default, only signed-in members can use the assistant (it uses GPU time).
    protected int $access_level = Auth::PRIV_USER;

    public function __construct(
        private readonly SearchService $search_service,
        private readonly RelationshipService $relationship_service,
        private readonly TreeService $tree_service,
        private readonly ChatLog $chat_log,
    ) {
    }

    public function boot(): void
    {
        View::registerNamespace($this->name(), $this->resourcesFolder() . 'views/');

        // Create/update the log table.
        try {
            $version = (int) $this->getPreference('schema_version', '0');

            if ($version < ChatLog::SCHEMA_VERSION) {
                $this->setPreference('schema_version', (string) $this->chat_log->updateSchema($version));
            }
        } catch (Throwable $ex) {
            Log::addErrorLog('AI chat: cannot create the log table: ' . $ex->getMessage());
        }
    }

    public function title(): string
    {
        return I18N::translate('AI assistant');
    }

    public function description(): string
    {
        return I18N::translate('Ask questions about the family tree using a local language model (OpenAI-compatible API, e.g. Strata).');
    }

    public function customModuleAuthorName(): string
    {
        return 'tomasuz';
    }

    public function customModuleVersion(): string
    {
        return self::VERSION;
    }

    public function customModuleLatestVersionUrl(): string
    {
        return 'https://raw.githubusercontent.com/tomasuz/webtrees-ai-chat/main/latest-version.txt';
    }

    public function customModuleSupportUrl(): string
    {
        return 'https://github.com/tomasuz/webtrees-ai-chat';
    }

    public function resourcesFolder(): string
    {
        return __DIR__ . '/../resources/';
    }

    /**
     * @return array<string,string>
     */
    public function customTranslations(string $language): array
    {
        $file = $this->resourcesFolder() . 'lang/' . $language . '.php';

        return is_file($file) ? require $file : [];
    }

    public function defaultMenuOrder(): int
    {
        return 80;
    }

    public function headContent(): string
    {
        return '<link rel="stylesheet" href="' . e($this->assetUrl('css/ai-chat.css')) . '">';
    }

    public function getMenu(Tree $tree): Menu|null
    {
        $parameters = [
            'module' => $this->name(),
            'action' => 'Chat',
            'tree'   => $tree->name(),
        ];

        // On an individual's page, open the chat with that individual as context.
        $request = Registry::container()->get(ServerRequestInterface::class);
        $route   = $request->getAttribute('route');

        if ($route instanceof Route && $route->name === IndividualPage::class && is_string($route->attributes['xref'] ?? null)) {
            $parameters['xref'] = $route->attributes['xref'];
        }

        return new Menu($this->title(), route('module', $parameters), 'menu-ai-chat', ['rel' => 'nofollow']);
    }

    public function getChatAction(ServerRequestInterface $request): ResponseInterface
    {
        $tree = Validator::attributes($request)->tree();
        $user = Validator::attributes($request)->user();

        Auth::checkComponentAccess($this, ModuleMenuInterface::class, $tree, $user);

        $xref  = Validator::queryParams($request)->isXref()->string('xref', '');
        $focus = $xref === '' ? null : Registry::individualFactory()->make($xref, $tree);

        if (!$focus instanceof Individual || !$focus->canShow()) {
            $focus = null;
        }

        return $this->viewResponse($this->name() . '::chat', [
            'title'   => $this->title(),
            'tree'    => $tree,
            'focus'   => $focus,
            'ask_url'     => route('module', ['module' => $this->name(), 'action' => 'Ask', 'tree' => $tree->name()]),
            'js_url'      => $this->assetUrl('js/ai-chat.js'),
            'log_enabled' => $this->setting('log_enabled') === '1',
        ]);
    }

    public function postAskAction(ServerRequestInterface $request): ResponseInterface
    {
        $tree = Validator::attributes($request)->tree();
        $user = Validator::attributes($request)->user();

        Auth::checkComponentAccess($this, ModuleMenuInterface::class, $tree, $user);

        $raw             = Validator::parsedBody($request)->string('messages', '');
        $focus_xref      = Validator::parsedBody($request)->isXref()->string('focus', '');
        $conversation_id = $this->conversationId(Validator::parsedBody($request)->string('conversation', ''));
        $start           = microtime(true);

        // The model may take minutes.  Release the session lock, so that the
        // user can keep using other pages meanwhile.
        Session::save();

        $messages = $this->validateMessages($raw);

        if ($messages === null) {
            return response(['error' => I18N::translate('Invalid request.')], 400);
        }

        $focus = $focus_xref === '' ? null : Registry::individualFactory()->make($focus_xref, $tree);
        if (!$focus instanceof Individual || !$focus->canShow()) {
            $focus = null;
        }

        $tools  = new GenealogyTools($tree, $this->search_service, $this->relationship_service);
        $client = new LlmClient(
            $this->setting('base_url'),
            $this->setting('api_key'),
            $this->setting('model'),
            max(10, (int) $this->setting('timeout')),
        );

        $thinking = match ($this->setting('thinking')) {
            'on'    => true,
            'off'   => false,
            default => null,
        };

        $conversation = [['role' => 'system', 'content' => $this->systemPrompt($tree, $focus)], ...$messages];
        $max_rounds   = max(1, min(20, (int) $this->setting('max_rounds')));
        $max_tokens   = max(256, (int) $this->setting('max_tokens'));
        $temperature  = (float) $this->setting('temperature');
        $answer       = '';
        $trace        = [];
        $usage        = ['model' => '', 'prompt_tokens' => 0, 'completion_tokens' => 0];
        $question     = end($messages)['content'];
        $log          = function (string|null $answer, string|null $error) use ($tree, $user, $request, $conversation_id, $focus, $question, &$trace, &$usage, $start): void {
            $this->logExchange($tree, $user, $request, $conversation_id, $focus, $question, $answer, $error, $trace, $usage, $start);
        };

        try {
            for ($round = 1; $round <= $max_rounds; $round++) {
                // In the last round, do not offer tools, so that the model must answer.
                $offer_tools = $round < $max_rounds;
                $response    = $client->chat($conversation, $offer_tools ? $tools->definitions() : [], $max_tokens, $temperature, $thinking);
                $reply       = $response['message'];
                $tool_calls  = $reply['tool_calls'] ?? [];

                $usage['model']             = $response['model'];
                $usage['prompt_tokens']     += $response['prompt_tokens'];
                $usage['completion_tokens'] += $response['completion_tokens'];

                $content     = is_string($reply['content'] ?? null) ? $reply['content'] : '';

                if (!$offer_tools || !is_array($tool_calls) || $tool_calls === []) {
                    $answer = $content;
                    break;
                }

                $conversation[] = ['role' => 'assistant', 'content' => $content, 'tool_calls' => $tool_calls];

                foreach ($tool_calls as $call) {
                    $name = is_string($call['function']['name'] ?? null) ? $call['function']['name'] : '';
                    $args = is_string($call['function']['arguments'] ?? null) ? json_decode($call['function']['arguments'], true) : [];

                    $result = $tools->execute($name, is_array($args) ? $args : []);

                    $conversation[] = [
                        'role'         => 'tool',
                        'tool_call_id' => is_string($call['id'] ?? null) ? $call['id'] : '',
                        'content'      => $result,
                    ];

                    $trace[] = ['tool' => $name, 'arguments' => $args, 'result' => mb_substr($result, 0, 3000)];
                }
            }
        } catch (Throwable $ex) {
            Log::addErrorLog('AI chat: ' . $ex->getMessage());
            $log(null, $ex->getMessage());

            $message = I18N::translate('The language model is not available.');

            if (Auth::isAdmin($user)) {
                $message .= ' ' . $ex->getMessage();
            }

            return response(['error' => $message], 502);
        }

        // Some models put their reasoning in <think> tags.
        $answer = trim((string) preg_replace('/<think>.*?<\/think>/s', '', $answer));

        if ($answer === '') {
            $log(null, 'Empty answer');

            return response(['error' => I18N::translate('The language model did not return an answer.')], 502);
        }

        $log($answer, null);

        $data = [
            'text' => $answer,
            'html' => Registry::markdownFactory()->markdown($answer, $tree),
        ];

        // Administrators can see which tools the model used, to check its answers.
        if (Auth::isAdmin($user)) {
            $data['trace'] = $trace;
        }

        return response($data);
    }

    public function getAdminAction(ServerRequestInterface $request): ResponseInterface
    {
        $this->layout = 'layouts/administration';

        $settings = [];
        foreach (self::DEFAULTS as $key => $default) {
            $settings[$key] = $this->setting($key);
        }

        // Show whether the language model server can be reached.
        try {
            $client = new LlmClient($settings['base_url'], $settings['api_key'], $settings['model'], 5);
            $status = I18N::translate('Connected. Available models: %s', e(implode(', ', $client->models(5))));
            $ok     = true;
        } catch (Throwable $ex) {
            $status = I18N::translate('Cannot connect: %s', e($ex->getMessage()));
            $ok     = false;
        }

        return $this->viewResponse($this->name() . '::admin', [
            'title'     => $this->title(),
            'settings'  => $settings,
            'status'    => $status,
            'status_ok' => $ok,
            'version'   => self::VERSION,
            'log_url'   => route('module', ['module' => $this->name(), 'action' => 'AdminLog']),
        ]);
    }

    public function postAdminAction(ServerRequestInterface $request): ResponseInterface
    {
        $params = Validator::parsedBody($request);

        $base_url = trim($params->string('base_url', ''));
        if (filter_var($base_url, FILTER_VALIDATE_URL) === false || preg_match('#^https?://#', $base_url) !== 1) {
            FlashMessages::addMessage(I18N::translate('The API address must be an http:// or https:// URL.'), 'danger');

            return redirect($this->getConfigLink());
        }

        $this->setPreference('base_url', $base_url);
        $this->setPreference('model', trim($params->string('model', '')));
        $this->setPreference('max_tokens', (string) max(256, min(131072, (int) $params->string('max_tokens', '4096'))));
        $this->setPreference('temperature', (string) max(0.0, min(2.0, (float) $params->string('temperature', '0.3'))));
        $this->setPreference('max_rounds', (string) max(1, min(20, (int) $params->string('max_rounds', '8'))));
        $this->setPreference('timeout', (string) max(10, min(3600, (int) $params->string('timeout', '300'))));
        $this->setPreference('extra_prompt', trim($params->string('extra_prompt', '')));

        $this->setPreference('log_enabled', $params->boolean('log_enabled', false) ? '1' : '0');
        $this->setPreference('log_retention_days', (string) max(0, min(36500, (int) $params->string('log_retention_days', '0'))));

        $thinking = $params->string('thinking', 'on');
        $this->setPreference('thinking', in_array($thinking, ['on', 'off', 'default'], true) ? $thinking : 'on');

        // An empty field keeps the stored key; the checkbox removes it.
        $api_key = trim($params->string('api_key', ''));
        if ($params->boolean('remove_api_key', false)) {
            $this->setPreference('api_key', '');
        } elseif ($api_key !== '') {
            $this->setPreference('api_key', $api_key);
        }

        FlashMessages::addMessage(I18N::translate('The preferences for the module “%s” have been updated.', $this->title()), 'success');

        return redirect($this->getConfigLink());
    }

    /**
     * The conversation log (administrators only - the action name contains "Admin").
     */
    public function getAdminLogAction(ServerRequestInterface $request): ResponseInterface
    {
        $this->layout = 'layouts/administration';

        $filters = $this->logFilters(Validator::queryParams($request));
        $page    = max(1, Validator::queryParams($request)->integer('page', 1));

        [$rows, $total] = $this->chat_log->search($filters, ($page - 1) * self::LOG_PAGE_SIZE, self::LOG_PAGE_SIZE);

        $trees   = $this->tree_service->all()->mapWithKeys(static fn (Tree $tree): array => [$tree->id() => $tree]);
        $entries = [];

        foreach ($rows as $row) {
            $tree       = $trees->get((int) $row->gedcom_id);
            $tool_calls = json_decode((string) $row->tool_calls, true);

            $entries[] = [
                'id'              => (int) $row->log_id,
                'time'            => Registry::timestampFactory()->fromString((string) $row->created_at)->isoFormat('YYYY-MM-DD HH:mm'),
                'tree'            => $tree,
                'user_name'       => (string) $row->user_name,
                'ip_address'      => (string) $row->ip_address,
                'conversation_id' => (string) $row->conversation_id,
                'focus_xref'      => (string) $row->focus_xref,
                'question'        => (string) $row->question,
                'answer_html'     => $row->answer === null ? '' : Registry::markdownFactory()->markdown((string) $row->answer, $tree),
                'error'           => (string) $row->error,
                'tool_calls'      => is_array($tool_calls) ? $tool_calls : [],
                'model'           => (string) $row->model,
                'duration'        => (int) $row->duration_ms / 1000,
                'tokens'          => (int) $row->prompt_tokens + (int) $row->completion_tokens,
            ];
        }

        return $this->viewResponse($this->name() . '::log', [
            'title'       => I18N::translate('AI assistant') . ' — ' . I18N::translate('Conversation log'),
            'module'      => $this->name(),
            'entries'     => $entries,
            'filters'     => $filters,
            'page'        => $page,
            'page_size'   => self::LOG_PAGE_SIZE,
            'pages'       => max(1, (int) ceil($total / self::LOG_PAGE_SIZE)),
            'total'       => $total,
            'trees'       => $trees,
            'log_enabled' => $this->setting('log_enabled') === '1',
            'config_url'  => $this->getConfigLink(),
            'css_url'     => $this->assetUrl('css/ai-chat.css'),
        ]);
    }

    public function postAdminLogDeleteAction(ServerRequestInterface $request): ResponseInterface
    {
        $params  = Validator::parsedBody($request);
        $filters = $this->logFilters($params);
        $log_id  = (int) $params->string('log_id', '0');

        $deleted = $log_id > 0 ? $this->chat_log->delete($log_id) : $this->chat_log->deleteMatching($filters);

        FlashMessages::addMessage(I18N::translate('Deleted entries: %s', I18N::number($deleted)), 'success');

        return redirect(route('module', ['module' => $this->name(), 'action' => 'AdminLog'] + array_filter($filters)));
    }

    /**
     * @return array{tree:int,user:string,search:string,conversation:string}
     */
    private function logFilters(Validator $params): array
    {
        return [
            'tree'         => (int) $params->string('tree', '0'),
            'user'         => trim($params->string('user', '')),
            'search'       => trim($params->string('search', '')),
            'conversation' => $this->conversationId($params->string('conversation', '')),
        ];
    }

    private function conversationId(string $id): string
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id) === 1 ? $id : '';
    }

    /**
     * Save a question and its answer (or error) in the log.  Never fails the request.
     *
     * @param list<array<string,mixed>>                                           $trace
     * @param array{model:string,prompt_tokens:int,completion_tokens:int}       $usage
     */
    private function logExchange(
        Tree $tree,
        UserInterface $user,
        ServerRequestInterface $request,
        string $conversation_id,
        Individual|null $focus,
        string $question,
        string|null $answer,
        string|null $error,
        array $trace,
        array $usage,
        float $start,
    ): void {
        if ($this->setting('log_enabled') !== '1') {
            return;
        }

        try {
            $this->chat_log->add([
                'gedcom_id'         => $tree->id(),
                'user_id'           => $user->id() > 0 ? $user->id() : null,
                'user_name'         => mb_substr($user->userName(), 0, 32),
                'ip_address'        => mb_substr(Validator::attributes($request)->string('client-ip', ''), 0, 45),
                'conversation_id'   => $conversation_id,
                'focus_xref'        => $focus?->xref() ?? '',
                'question'          => $question,
                'answer'            => $answer,
                'error'             => $error === null ? null : mb_substr($error, 0, 2000),
                'tool_calls'        => $trace === [] ? null : (string) json_encode($trace, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
                'model'             => mb_substr($usage['model'], 0, 255),
                'duration_ms'       => (int) round((microtime(true) - $start) * 1000),
                'prompt_tokens'     => $usage['prompt_tokens'],
                'completion_tokens' => $usage['completion_tokens'],
            ]);

            $this->chat_log->purgeOlderThan((int) $this->setting('log_retention_days'));
        } catch (Throwable $ex) {
            Log::addErrorLog('AI chat: cannot save the log: ' . $ex->getMessage());
        }
    }

    private function setting(string $key): string
    {
        return $this->getPreference($key, self::DEFAULTS[$key] ?? '');
    }

    /**
     * @return list<array{role:string,content:string}>|null
     */
    private function validateMessages(string $raw): array|null
    {
        try {
            $history = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($history) || $history === []) {
            return null;
        }

        $messages = [];

        foreach (array_slice($history, -self::MAX_HISTORY) as $message) {
            if (
                !is_array($message) ||
                !array_key_exists('role', $message) ||
                !in_array($message['role'], ['user', 'assistant'], true) ||
                !is_string($message['content'] ?? null)
            ) {
                return null;
            }

            $messages[] = ['role' => $message['role'], 'content' => mb_substr($message['content'], 0, self::MAX_MESSAGE_LENGTH)];
        }

        $last = end($messages);

        return $last['role'] === 'user' && trim($last['content']) !== '' ? $messages : null;
    }

    private function systemPrompt(Tree $tree, Individual|null $focus): string
    {
        $lines = [
            'You are a genealogy research assistant for the family tree "' . $tree->title() . '" in webtrees.',
            'Today is ' . date('Y-m-d') . '. The website language is ' . I18N::locale()->endonym() . '. Answer in the language of the user\'s question.',
            'You know nothing about this family tree except what the tools return. For EVERY question, call the tools again to get the facts you need, even if earlier messages in the conversation seem to contain them: earlier answers are summaries and often omit details such as death dates.',
            'Every name, date, place, number and relationship in your answer must come from a tool result. Never invent or estimate them. If the tools do not return the information, say that it is not in the tree.',
            'When comparing or counting (oldest, longest-lived, how many), first get the data of every individual involved, then compute carefully.',
            'Refer to individuals and families by their identifier between @ signs, for example @I123@ or @F45@. These are shown to the user as links with the full name, so do not also write the name next to them.',
            'Some records are private or hidden from the current user; their name is shown as "' . I18N::translate('Private') . '". Do not speculate about hidden information.',
            'Be concise. You may use Markdown lists and tables.',
        ];

        if ($focus instanceof Individual) {
            $lines[] = 'The user is looking at the page of @' . $focus->xref() . '@ (' . trim(html_entity_decode(strip_tags($focus->fullName()), ENT_QUOTES | ENT_HTML5, 'UTF-8')) . '). Words like "this person", "he" or "she" usually refer to this individual.';
        }

        $extra = trim($this->setting('extra_prompt'));

        if ($extra !== '') {
            $lines[] = $extra;
        }

        return implode("\n", $lines);
    }
}
