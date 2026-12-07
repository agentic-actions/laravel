<?php

namespace AgenticActions\Mcp;

use AgenticActions\ActionContext;
use AgenticActions\Approvals\ApprovalCard;
use AgenticActions\Approvals\ApprovalTicket;
use AgenticActions\Effect;
use AgenticActions\Elicitation\Form;
use AgenticActions\Exposure\Entry;
use AgenticActions\Pipeline\Door;
use AgenticActions\Pipeline\OutcomeKind;
use AgenticActions\Runner;
use AgenticActions\Schema\AdvertisedSchema;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Throwable;

/**
 * One listed action as an MCP tool, built per request for one caller. The list was filtered when the server booted,
 * and the Runner checks everything again on the call, so the tool itself gates nothing.
 *
 * @internal
 */
final class McpTool extends Tool
{
    /**
     * The argument a confirmed action's call carries its confirmation code in.
     */
    public const CONFIRM = 'confirm';

    /**
     * Create the tool from a listed entry, for this caller.
     *
     * @param  string|null  $argument  the tenant argument it takes on the base path (mcp.tenant_argument), or null
     * @param  string|null  $tenant  the name of the tenant a call runs in, which its answers name; null when listing
     * @param  Form|null  $form  the form whose answer this call carries (filled()); null on every other call
     * @param  array<string, mixed>  $values  that answer's content(), which runs over the client's arguments
     * @param  ApprovalTicket|null  $ticket  the confirmation this call carries (confirmed()); null on every other call
     */
    public function __construct(
        private readonly Entry $entry,
        public readonly ActionContext $context,
        private readonly ?string $argument = null,
        public readonly ?string $tenant = null,
        private readonly ?Form $form = null,
        private readonly array $values = [],
        private readonly ?ApprovalTicket $ticket = null,
    ) {
        $this->name = $entry->name;
        $this->title = $entry->title ?? Str::headline($entry->name);
        $this->description = $entry->description;
    }

    /**
     * What agents are offered: agentSchema() or schema(), minus the context's fixed keys.
     *
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        $types = app(AdvertisedSchema::class)->types($this->entry->action(), $schema, $this->context);
        $locale = (string) config('app.locale');

        // The same optional properties for every caller, so a client that keeps one list keeps it for everyone.
        return [
            ...($this->argument === null ? [] : [$this->argument => $schema->string()->description(TenantArgument::translate('argument', [], $locale))]),
            ...$types,
            ...($this->confirms() && self::codes() ? [self::CONFIRM => $schema->string()->description((string) trans('agentic-actions::mcp.confirm_argument', [], $locale))] : []),
        ];
    }

    /**
     * Whether a client without forms confirms with a one-time code (mcp.confirm_code), rather than being refused.
     */
    public static function codes(): bool
    {
        return config('agentic-actions.mcp.confirm_code', true) !== false;
    }

    /**
     * Whether each call waits for the person's confirmation: a Destructive or External action #[Expose(mcp: 'confirm')]
     * opened.
     */
    public function confirms(): bool
    {
        return $this->entry->confirmsOnMcp();
    }

    /**
     * What the person confirms for this call, or null when it runs or is refused as it is (nothing then runs without
     * a claim): Runner::preview() on the MCP door, for a confirmed action only.
     *
     * @param  array<string, mixed>  $arguments
     */
    public function card(array $arguments): ?ApprovalCard
    {
        $card = $this->confirms() ? app(Runner::class)->preview($this->entry, $this->own($arguments), $this->context, [], Door::Mcp) : null;

        return $card instanceof ApprovalCard ? $card : null;
    }

    /**
     * The same tool, run on the ticket naming the claim the person's confirmation minted, which step 8 takes once.
     */
    public function confirmed(ApprovalTicket $ticket): self
    {
        return new self($this->entry, $this->context, $this->argument, $this->tenant, null, [], $ticket);
    }

    /**
     * Whether the action's advertised schema already has this key at its top level, where the tenant argument goes:
     * such an action is not served on the base path, and actions:check fails it.
     */
    public static function advertises(Entry $entry, ActionContext $context, string $key): bool
    {
        return array_key_exists($key, (array) (app(AdvertisedSchema::class)->node($entry->action(), $context)['properties'] ?? []));
    }

    /**
     * Hints for the client from the live effect and the action's own hints; never the gate. A Write may overwrite, so
     * it says destructive unless it declares $additive; a Destructive or External action always does. An External
     * action always reaches outside the app.
     *
     * @return array<string, bool>
     */
    public function annotations(): array
    {
        $effect = $this->entry->effect;
        $read = $effect === Effect::Read;

        return [
            'readOnlyHint' => $read,
            ...($read ? [] : ['destructiveHint' => $effect !== Effect::Write || ! $this->entry->additive]),
            'idempotentHint' => $this->entry->idempotent,
            'openWorldHint' => $this->entry->openWorld || $effect === Effect::External,
        ];
    }

    /**
     * The form a person fills for this call, or null when it runs or is refused as it is: Runner::preview() on the
     * MCP door, for an action with $askForMissing only.
     *
     * @param  array<string, mixed>  $arguments
     */
    public function form(array $arguments): ?Form
    {
        $form = $this->entry->asks ? app(Runner::class)->preview($this->entry, $this->own($arguments), $this->context, [], Door::Mcp) : null;

        return $form instanceof Form ? $form : null;
    }

    /**
     * The same tool, run with the person's values over the client's arguments, on a ticket carrying the form (so no
     * validation message quoting a value reaches the model), and answering first which fields were filled.
     *
     * @param  array<string, mixed>  $values  $form->content() of the accepted answer
     */
    public function filled(Form $form, array $values): self
    {
        return new self($this->entry, $this->context, $this->argument, $this->tenant, $form, $values);
    }

    /**
     * A sentence naming the tenant the call ran in, on the base path; the sentence as it is elsewhere.
     */
    public function named(string $sentence): string
    {
        return $this->tenant === null ? $sentence : TenantArgument::translate('in_tenant', ['tenant' => $this->tenant, 'sentence' => $sentence], $this->context->locale);
    }

    /**
     * The client's arguments without the tenant argument, which only chose the tenant, and without the confirmation
     * code, which only named the claim.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function own(array $arguments): array
    {
        if ($this->argument !== null) {
            unset($arguments[$this->argument]);
        }

        if ($this->confirms()) {
            unset($arguments[self::CONFIRM]);
        }

        return $arguments;
    }

    /**
     * Run the action through the MCP door. A refusal is an error result carrying the agent sentence; never throws.
     */
    public function handle(Request $request): Response
    {
        try {
            $context = match (true) {
                $this->form !== null => $this->context->withApproval(new ApprovalTicket(null, null, $this->form)),
                $this->ticket !== null => $this->context->withApproval($this->ticket),
                default => $this->context,
            };
            $arguments = $this->own($this->form?->merge($request->all(), $this->values) ?? $request->all());
            $outcome = app(Runner::class)->run($this->entry, $arguments, $context, Door::Mcp);
            $sentence = $this->named(($this->form === null ? '' : $this->form->filled($this->values).' ').$outcome->forModel());

            return $outcome->kind() === OutcomeKind::Ok ? Response::text($sentence) : Response::error($sentence);
        } catch (Throwable $exception) {
            report($exception);

            return Response::error($this->named((string) trans('agentic-actions::model.failed', [], $this->context->locale)));
        }
    }
}
