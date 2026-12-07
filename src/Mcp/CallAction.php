<?php

namespace AgenticActions\Mcp;

use AgenticActions\Approvals\ApprovalCard;
use AgenticActions\Approvals\ApprovalClaims;
use AgenticActions\Approvals\ApprovalTicket;
use AgenticActions\Elicitation\Form;
use Generator;
use Illuminate\Support\Facades\Crypt;
use Laravel\Mcp\Enums\ErrorCode;
use Laravel\Mcp\Enums\MetaKey;
use Laravel\Mcp\Exceptions\JsonRpcException;
use Laravel\Mcp\Server\Methods\CallTool;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\ToolInvoker;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;
use stdClass;
use Throwable;

/**
 * tools/call as laravel/mcp answers it, except for an action that asks and for one each of whose calls the person
 * confirms. For an asking action, a non-legacy request whose client declares form elicitation gets an
 * InputRequiredResult for a call missing fields a form can hold, and its retry with the answer and the request state
 * runs the action with the person's values, through every check a direct call runs. Every other client and call gets
 * CallTool's answer, the refusal naming the fields included. A confirmed action (#[Expose(mcp: 'confirm')]) runs only
 * on a single-use claim ApprovalClaims minted for the person, the connection, the tenant, the action and the input:
 * a client that shows forms confirms it in a form, any other sends back the code its first answer gave.
 *
 * @upstream The package answers tools/call itself, so an action can ask for input or for a confirmation.
 *
 * @internal
 */
final class CallAction extends CallTool
{
    /**
     * The request state's purpose: no other payload the app's key encrypted verifies as one.
     */
    private const PURPOSE = 'agentic-actions.mcp-form';

    /**
     * The purpose of a confirmation form's request state, which a form's state never verifies as, nor the reverse.
     */
    private const CONFIRM_PURPOSE = 'agentic-actions.mcp-confirm';

    /**
     * No form: CallTool's answer. No state, a stale one (expired, or bound to another credential, person, tenant, tool,
     * arguments or form) or no answer under the tool's name: a fresh InputRequiredResult. Decline or cancel: an error
     * result, nothing ran. Accept: a new InputRequiredResult while the action's own rules refuse the answer, else the
     * run, whose result first names the filled fields.
     *
     * @return Generator<JsonRpcResponse>|JsonRpcResponse
     *
     * @throws JsonRpcException -32602 for a request state that does not decrypt to this package's payload, or an answer
     *                          that is not an elicitation result
     */
    public function handle(JsonRpcRequest $request, ServerContext $context): Generator|JsonRpcResponse
    {
        $tool = $context->tools()->first(fn (Tool $tool): bool => $tool->name() === $request->get('name'));

        if ($tool instanceof McpTool && $tool->confirms()) {
            return $this->confirm($request, $context, $tool);
        }

        $form = $tool instanceof McpTool && self::formCapable($request) ? $tool->form($request->toRequest()->all()) : null;

        if (! $tool instanceof McpTool || $form === null) {
            return parent::handle($request, $context);
        }

        $responses = $request->get('inputResponses', []);
        $answer = is_array($responses) ? ($responses[$tool->name()] ?? null) : false;

        if ($request->get('requestState') === null || ! self::verified($request, $form) || $answer === null) {
            return self::inputRequired($request, $tool, $form);
        }

        $content = is_array($answer) ? ($answer['content'] ?? []) : null;

        if (! is_array($answer) || ! in_array($answer['action'] ?? null, ['accept', 'decline', 'cancel'], true) || ! is_array($content) || ($content !== [] && array_is_list($content))) {
            throw new JsonRpcException('Invalid params: the [inputResponses] entry is not an elicitation result.', ErrorCode::INVALID_PARAMS->value, $request->id);
        }

        if ($answer['action'] !== 'accept') {
            $text = (string) trans('agentic-actions::model.'.($answer['action'] === 'decline' ? 'form_declined' : 'form_cancelled'), ['fields' => implode(', ', $form->fields)], $form->context->locale);

            return JsonRpcResponse::result($request->id, ['content' => [['type' => 'text', 'text' => $tool->named($text)]], 'isError' => true]);
        }

        $values = $form->content($content);
        $again = $tool->form($form->merge($request->toRequest()->all(), $values));

        return $again !== null && array_diff(array_keys($again->errors), $form->fields) === []
            ? self::inputRequired($request, $tool, $form, $values, $again->errors)
            : (new ToolInvoker)->invoke($tool->filled($form, $values), $request);
    }

    /**
     * A call to a confirmed action. One that would not reach a confirmation as it is (refused, invalid) gets its real
     * answer, and nothing runs without a claim. A client that shows forms is asked in a confirmation form; any other gets
     * a one-time code on its first call, and its call with the code runs once, only while the code was minted for this
     * person, connection, tenant, action and input and has not expired or been used. A code that does not fit runs
     * nothing, and is spent when it was minted for another call.
     *
     * @return Generator<JsonRpcResponse>|JsonRpcResponse
     *
     * @throws JsonRpcException as CallTool does for a mirrored header that does not match, and as confirmByForm() does
     *
     * @upstream Mirrored headers are checked only on a laravel/mcp whose context carries them.
     */
    private function confirm(JsonRpcRequest $request, ServerContext $context, McpTool $tool): Generator|JsonRpcResponse
    {
        // A laravel/mcp without mirrored headers has no headers on its context and nothing to check.
        if (isset($context->headers)) {
            $this->validateMirroredHeaders($tool, $request, $context->headers);
        }

        $arguments = $request->toRequest()->all();
        $card = $tool->card($arguments);

        if ($card === null) {
            return (new ToolInvoker)->invoke($tool, $request);
        }

        $connection = self::connection();
        $claims = app(ApprovalClaims::class);

        if (self::formCapable($request)) {
            return self::confirmByForm($request, $tool, $card, $connection, $claims);
        }

        if (! McpTool::codes()) {
            return self::error($request, $tool->named(self::line($tool, 'mcp.confirm_no_form')).self::data($card));
        }

        $code = $arguments[McpTool::CONFIRM] ?? null;

        if ($code === null || (is_string($code) && trim($code) === '')) {
            return self::code($request, $tool, $card, $connection, $claims);
        }

        if (is_string($code) && $claims->holds($connection, $code, $card)) {
            return (new ToolInvoker)->invoke($tool->confirmed(new ApprovalTicket($connection, $code)), $request);
        }

        if (is_string($code) && $claims->minted($connection, $code)) {
            $claims->burn($connection, $code);
        }

        return self::error($request, $tool->named(self::line($tool, 'mcp.confirm_invalid', ['field' => McpTool::CONFIRM])));
    }

    /**
     * A confirmation form, or its answer. No state or no answer under the tool's name: a fresh form. Decline or cancel:
     * the claim spent, an error result, nothing ran. Accept: the run on the state's claim while it waits for this very
     * call; else, an expired, used or other call's claim, a fresh form (the other call's claim spent).
     *
     * @throws JsonRpcException -32602 for a request state that does not decrypt to a confirmation's, or an answer that
     *                          is not an elicitation result
     */
    private static function confirmByForm(JsonRpcRequest $request, McpTool $tool, ApprovalCard $card, string $connection, ApprovalClaims $claims): Generator|JsonRpcResponse
    {
        $responses = $request->get('inputResponses', []);
        $answer = is_array($responses) ? ($responses[$tool->name()] ?? null) : false;

        if ($request->get('requestState') === null || $answer === null) {
            return self::confirmation($request, $tool, $card, $connection, $claims);
        }

        $nonce = self::nonce($request);

        if (! is_array($answer) || ! in_array($answer['action'] ?? null, ['accept', 'decline', 'cancel'], true)) {
            throw new JsonRpcException('Invalid params: the [inputResponses] entry is not an elicitation result.', ErrorCode::INVALID_PARAMS->value, $request->id);
        }

        $held = $nonce !== null && $claims->holds($connection, $nonce, $card);

        if (! $held || $answer['action'] !== 'accept') {
            if ($nonce !== null && $claims->minted($connection, $nonce)) {
                $claims->burn($connection, $nonce);
            }
        }

        return match (true) {
            $answer['action'] === 'decline' => self::error($request, $tool->named(self::line($tool, 'model.declined'))),
            $answer['action'] === 'cancel' => self::error($request, $tool->named(self::line($tool, 'mcp.confirm_cancelled'))),
            ! $held => self::confirmation($request, $tool, $card, $connection, $claims),
            default => (new ToolInvoker)->invoke($tool->confirmed(new ApprovalTicket($connection, (string) $nonce)), $request),
        };
    }

    /**
     * The first answer to a client without forms: an error result saying what the call does (the card, as data after
     * the dashes) and the one-time code to call again with once the person agreed.
     */
    private static function code(JsonRpcRequest $request, McpTool $tool, ApprovalCard $card, string $connection, ApprovalClaims $claims): JsonRpcResponse
    {
        $code = bin2hex(random_bytes(8));
        $ttl = ApprovalClaims::confirmTtl();

        if (! $claims->mint($connection, $code, $card, $ttl)) {
            return self::error($request, $tool->named(self::line($tool, 'model.failed')));
        }

        $sentence = self::line($tool, 'mcp.confirm_required', ['action' => $tool->name(), 'field' => McpTool::CONFIRM, 'code' => $code, 'minutes' => (int) ceil($ttl / 60)]);

        return self::error($request, $tool->named($sentence).self::data($card));
    }

    /**
     * What the call does, as data after the dashes: the card's title, summary and rule.
     */
    private static function data(ApprovalCard $card): string
    {
        $data = ['confirm' => ['title' => $card->title, 'summary' => $card->summary, ...($card->rule === null ? [] : ['rule' => $card->rule])]];

        return "\n---\n".json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * resultType input_required: one elicitation/create keyed by the tool's name, whose message is the card (naming the
     * tenant on the base path) and whose form holds no field, and a fresh request state naming a fresh claim.
     */
    private static function confirmation(JsonRpcRequest $request, McpTool $tool, ApprovalCard $card, string $connection, ApprovalClaims $claims): JsonRpcResponse
    {
        $nonce = bin2hex(random_bytes(16));
        $ttl = ApprovalClaims::confirmTtl();

        if (! $claims->mint($connection, $nonce, $card, $ttl)) {
            return self::error($request, $tool->named(self::line($tool, 'model.failed')));
        }

        $message = implode("\n", [
            $card->title,
            ...array_map(fn (array $row): string => "{$row['label']}: {$row['value']}", $card->summary),
            ...($card->rule === null ? [] : [$card->rule]),
        ]);

        if ($tool->tenant !== null) {
            $message = TenantArgument::translate('in_tenant_form', ['tenant' => $tool->tenant, 'message' => $message], $tool->context->locale);
        }

        return JsonRpcResponse::result($request->id, [
            'resultType' => 'input_required',
            'inputRequests' => [$tool->name() => ['method' => 'elicitation/create', 'params' => [
                'mode' => 'form',
                'message' => $message,
                'requestedSchema' => ['type' => 'object', 'properties' => new stdClass],
            ]]],
            'requestState' => Crypt::encryptString(json_encode(['v' => 1, 'p' => self::CONFIRM_PURPOSE, 'n' => $nonce, 'e' => now()->addSeconds($ttl)->getTimestamp()], JSON_THROW_ON_ERROR)),
        ]);
    }

    /**
     * The claim a confirmation form's request state names, or null once it expired.
     *
     * @throws JsonRpcException -32602 when it does not decrypt to a confirmation's payload
     */
    private static function nonce(JsonRpcRequest $request): ?string
    {
        try {
            $state = $request->get('requestState');
            $payload = is_string($state) ? json_decode(Crypt::decryptString($state), true, 4, JSON_THROW_ON_ERROR) : null;
        } catch (Throwable) {
            $payload = null;
        }

        if (! is_array($payload) || ($payload['v'] ?? null) !== 1 || ($payload['p'] ?? null) !== self::CONFIRM_PURPOSE || ! is_string($payload['n'] ?? null) || ! is_int($payload['e'] ?? null)) {
            throw new JsonRpcException('Invalid params: the [requestState] does not verify.', ErrorCode::INVALID_PARAMS->value, $request->id);
        }

        return $payload['e'] >= now()->getTimestamp() ? $payload['n'] : null;
    }

    /**
     * The connection a confirmation's claim belongs to: "mcp:" and a hash of the request's bearer token, whichever guard
     * reads it; "mcp:-" without one, the person alone.
     */
    private static function connection(): string
    {
        $bearer = request()->bearerToken();

        return 'mcp:'.($bearer === null ? '-' : hash('sha256', $bearer));
    }

    /**
     * A package line in the call's locale.
     *
     * @param  array<string, string|int>  $replace
     */
    private static function line(McpTool $tool, string $key, array $replace = []): string
    {
        return (string) trans("agentic-actions::{$key}", $replace, $tool->context->locale);
    }

    /**
     * An error result carrying one sentence, the shape a refused call has.
     */
    private static function error(JsonRpcRequest $request, string $text): JsonRpcResponse
    {
        return JsonRpcResponse::result($request->id, ['content' => [['type' => 'text', 'text' => $text]], 'isError' => true]);
    }

    /**
     * Whether the request is not legacy and its client capabilities hold elicitation as {} or with "form".
     */
    private static function formCapable(JsonRpcRequest $request): bool
    {
        $elicitation = $request->isLegacy() ? null : ($request->meta()[MetaKey::CLIENT_CAPABILITIES->value]['elicitation'] ?? null);

        return is_array($elicitation) && ($elicitation === [] || array_key_exists('form', $elicitation));
    }

    /**
     * resultType input_required: one elicitation/create keyed by the tool's name, holding MCP's standard keys only, and
     * a fresh request state: the purpose, binding() and the expiry, encrypted and authenticated with the app's key.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, list<string>>  $errors
     */
    private static function inputRequired(JsonRpcRequest $request, McpTool $tool, Form $form, array $values = [], array $errors = []): JsonRpcResponse
    {
        $expires = now()->addSeconds(max(1, (int) config('agentic-actions.approvals.ttl', 1800)))->getTimestamp();
        $params = $form->params(false, $values, $errors);

        // On the base path the form names the tenant the call runs in.
        if ($tool->tenant !== null && is_string($params['message'] ?? null)) {
            $params['message'] = TenantArgument::translate('in_tenant_form', ['tenant' => $tool->tenant, 'message' => $params['message']], $form->context->locale);
        }

        return JsonRpcResponse::result($request->id, [
            'resultType' => 'input_required',
            'inputRequests' => [$tool->name() => ['method' => 'elicitation/create', 'params' => $params]],
            'requestState' => Crypt::encryptString(json_encode(['v' => 1, 'p' => self::PURPOSE, 'b' => self::binding($form), 'e' => $expires], JSON_THROW_ON_ERROR)),
        ]);
    }

    /**
     * Whether the retry's request state binds this form and credential and has not expired.
     *
     * @throws JsonRpcException -32602 when it does not decrypt to this package's payload
     */
    private static function verified(JsonRpcRequest $request, Form $form): bool
    {
        try {
            $state = $request->get('requestState');
            $payload = is_string($state) ? json_decode(Crypt::decryptString($state), true, 4, JSON_THROW_ON_ERROR) : null;
        } catch (Throwable) {
            $payload = null;
        }

        if (! is_array($payload) || ($payload['v'] ?? null) !== 1 || ($payload['p'] ?? null) !== self::PURPOSE || ! is_string($payload['b'] ?? null) || ! is_int($payload['e'] ?? null)) {
            throw new JsonRpcException('Invalid params: the [requestState] does not verify.', ErrorCode::INVALID_PARAMS->value, $request->id);
        }

        return $payload['e'] >= now()->getTimestamp() && hash_equals(self::binding($form), $payload['b']);
    }

    /**
     * SHA-256 of what a state binds: Form::binding() (the action, person, tenant and the arguments' fingerprint) with the
     * credential (a hash of the request's bearer token, whichever guard reads it: Sanctum's, an OAuth access token or
     * the app's own; "-" without one, the person alone), then the requestedSchema.
     */
    private static function binding(Form $form): string
    {
        $bearer = request()->bearerToken();
        $credential = $bearer === null ? '-' : hash('sha256', $bearer);

        return hash('sha256', $form->binding($credential, 'mcp')."\n".json_encode($form->schema, JSON_THROW_ON_ERROR));
    }
}
