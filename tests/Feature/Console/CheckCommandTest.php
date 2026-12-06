<?php

use AgenticActions\Console\Checks;
use AgenticActions\Console\Finding;
use AgenticActions\Discovery\Manifest;
use AgenticActions\Discovery\Scanner;
use AgenticActions\Discovery\Snapshot;
use AgenticActions\Facades\Actions;
use AgenticActions\Support\PackageStatus;
use AgenticActions\Views\Column;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Tests\Fixtures\Actions\CreateNote;
use Tests\Fixtures\Actions\LateAuthorize;
use Tests\Fixtures\Actions\ListNotes;
use Tests\Fixtures\Actions\PlainNote;
use Tests\Fixtures\Actions\TeamNote;
use Tests\Fixtures\Actions\TracedNote;
use Tests\Fixtures\Ai\AliasedToolsAgent;
use Tests\Fixtures\Ai\MixedAgent;
use Tests\Fixtures\Ai\NoHasToolsAgent;
use Tests\Fixtures\Ai\NotesAgent;
use Tests\Fixtures\Ai\OwnToolsAgent;
use Tests\Fixtures\Ai\ParentToolsAgent;
use Tests\Fixtures\Ai\TraitlessToolsetAgent;
use Tests\Fixtures\Authorize\TwoStepAuthorize;
use Tests\Fixtures\Checks\CachedSearchOnly;
use Tests\Fixtures\Checks\EmptyRequiredOutput;
use Tests\Fixtures\Checks\ExportCSVNotes;
use Tests\Fixtures\Checks\FileBehindAgentSchema;
use Tests\Fixtures\Checks\FileForAgents;
use Tests\Fixtures\Checks\ForbiddenSecret;
use Tests\Fixtures\Checks\HttpOnlyAttributes;
use Tests\Fixtures\Checks\IdEarlyAuthorize;
use Tests\Fixtures\Checks\IdScopedExists;
use Tests\Fixtures\Checks\IdUnscopedExists;
use Tests\Fixtures\Checks\ImportCSVNotesAction;
use Tests\Fixtures\Checks\MisnamedDeferral;
use Tests\Fixtures\Checks\OrderWithoutShouldRegister;
use Tests\Fixtures\Checks\OrderWithTwoStepAuthorize;
use Tests\Fixtures\Checks\RulesNeedActor;
use Tests\Fixtures\Checks\RulesOnlyAgentKey;
use Tests\Fixtures\Checks\TenantKeyInSchema;
use Tests\Fixtures\Checks\UnsupportedUnion;
use Tests\Fixtures\Deferred\DroppedGroupAgent;
use Tests\Fixtures\Deferred\NoteStats;
use Tests\Fixtures\Deferred\OwnGroupAgent;
use Tests\Fixtures\Discovery\Deferring\DeferringDesk;
use Tests\Fixtures\Discovery\Deferring\SearchDesk;
use Tests\Fixtures\Discovery\Toolsets\SupportNote;
use Tests\Fixtures\Hints\AdditiveDelete;
use Tests\Fixtures\Hints\AdditiveInvite;
use Tests\Fixtures\Hints\AdditiveRead;
use Tests\Fixtures\Initialize\InitializesWithoutMethod;
use Tests\Fixtures\Initialize\InitializingDataset;
use Tests\Fixtures\Initialize\InitializingWrite;
use Tests\Fixtures\Initialize\OwnInitialize;
use Tests\Fixtures\Initialize\OwnInitializeOnWrite;
use Tests\Fixtures\Initialize\ShowShareLink;
use Tests\Fixtures\Mcp\Actions\McpTeamRead;
use Tests\Fixtures\Mcp\Confirm\ConfirmDeletePost;
use Tests\Fixtures\Mcp\Confirm\ConfirmRead;
use Tests\Fixtures\Mcp\Confirm\ConfirmShadowed;
use Tests\Fixtures\Mcp\Extra\McpAddPost;
use Tests\Fixtures\Misconfigured\NoAuthorize;
use Tests\Fixtures\Misconfigured\UndeclaredEffect;
use Tests\Fixtures\Misconfigured\WebWithAgentSchema;
use Tests\Fixtures\Tenancy\TeamScope;
use Tests\Fixtures\Views\GuardedPosts;
use Tests\Fixtures\Views\Invalid\BadColumns;
use Tests\Fixtures\Views\Invalid\WriteWithTable;
use Tests\Fixtures\Views\PostsByStatus;
use Tests\Fixtures\Views\PostStats;
use Tests\Fixtures\Views\ViewsAgent;
use Workbench\App\Models\Team;
use Workbench\App\Models\User;

const STRICT_RECIPE = 'the "Strict agent schemas (no ids)" recipe (https://agentic-actions.com/recipes#strict-agent-schemas-no-ids): agentSchema() plus fromAgent().';

const RENAMED_NOTES = ImportCSVNotesAction::class.": its name is now [import-csv-notes], since a run of capitals is one word; 0.9.0-beta.3 and earlier named it [import-c-s-v-notes]. What calls it by the old name, such as its route's name or URL, the TypeScript file, an agent, an MCP client or actions:run, needs the new one. Keep the old name with protected string \$name = 'import-c-s-v-notes'; or update those callers, then run php artisan actions:check --update.";

beforeEach(function () {
    $this->fixtures = dirname(__DIR__, 2).'/Fixtures';
    $this->snapshot = Snapshot::path();
    $this->manifest = Manifest::path($this->app);

    // The user model on Sanctum's trait, as the MCP guard row expects after php artisan install:api.
    config(['auth.providers.users.model' => User::class]);

    File::delete([$this->snapshot, $this->manifest]);
});

afterEach(function () {
    File::delete([$this->snapshot, $this->manifest]);
});

/**
 * Run actions:check and return its exit code and everything it printed.
 *
 * @param  array<string, mixed>  $parameters
 * @return array{0: int, 1: string}
 */
function checkActionsCommand(array $parameters = []): array
{
    $code = Artisan::call('actions:check', $parameters);

    return [$code, Artisan::output()];
}

/**
 * The findings for exactly these classes (and paths), as [level, row, message] triples, the Snapshot row left out.
 *
 * @param  list<class-string>  $classes
 * @param  list<string>  $paths
 * @return list<array{0: string, 1: string, 2: string}>
 */
function findingsFor(array $classes, array $paths = [], bool $production = false): array
{
    config(['agentic-actions.discovery.paths' => $paths, 'agentic-actions.discovery.classes' => $classes]);

    return array_values(array_map(
        fn (Finding $finding): array => [$finding->level, $finding->row, $finding->message],
        array_filter(app(Checks::class)->run($production), fn (Finding $finding): bool => $finding->row !== 'Snapshot'),
    ));
}

/**
 * Write actions.exposure.json as 0.9.0-beta.3 wrote it for ImportCSVNotesAction: its row under the name that release
 * derived, import-c-s-v-notes, naming the given class.
 */
function writeSnapshotBeforeAcronyms(string $class = ImportCSVNotesAction::class): void
{
    Snapshot::write([
        'version' => 1,
        'actions' => ['import-c-s-v-notes' => ['class' => $class, 'effect' => 'write', 'web' => false, 'agents' => [], 'mcp' => false, 'tenant_scoped' => false]],
        'agents' => [],
    ]);
}

/**
 * The findings of one row.
 *
 * @param  list<array{0: string, 1: string, 2: string}>  $findings
 * @return list<array{0: string, 1: string, 2: string}>
 */
function inRow(array $findings, string $row): array
{
    return array_values(array_filter($findings, fn (array $finding): bool => $finding[1] === $row));
}

describe('the snapshot', function () {
    it('fails without the snapshot, and --update writes it so the next run passes on the shared fixtures', function (PackageStatus $ai) {
        if ($ai === PackageStatus::Installed) {
            $this->skipUnlessAi();
        }

        $this->usePackages(['laravel/ai' => $ai]);

        [$missingCode, $missing] = checkActionsCommand();
        [$updateCode, $update] = checkActionsCommand(['--update' => true]);
        [$code, $output] = checkActionsCommand();

        expect($missingCode)->toBe(1)
            ->and($missing)->toContain("✗ [Snapshot] {$this->snapshot} is missing: run php artisan actions:check --update")
            ->and($updateCode)->toBe(0)
            ->and($update)->toContain("Wrote {$this->snapshot}.")
            ->and(File::get($this->snapshot))->toBe(Snapshot::encode(Snapshot::build(app(Scanner::class)->scan(config('agentic-actions.discovery.paths')))))
            ->and($code)->toBe(0)
            ->and($output)->not->toContain('✗');
    })->with(['laravel/ai installed' => PackageStatus::Installed, 'laravel/ai missing' => PackageStatus::Missing]);

    it('names the default snapshot file in its message', function () {
        config(['agentic-actions.snapshot' => 'actions.exposure.json']);

        expect(inRow(array_map(
            fn (Finding $finding): array => [$finding->level, $finding->row, $finding->message],
            app(Checks::class)->run(),
        ), 'Snapshot'))->toBe([['fail', 'Snapshot', 'actions.exposure.json is missing: run php artisan actions:check --update']]);
    });

    it('fails a stale snapshot and names the added, removed and changed actions', function () {
        $snapshot = Snapshot::build(app(Scanner::class)->scan(config('agentic-actions.discovery.paths')));

        unset($snapshot['actions']['plain-note']);
        $snapshot['actions']['ghost-note'] = ['class' => 'App\Actions\GhostNote', 'effect' => 'write', 'web' => true, 'agents' => [], 'mcp' => false, 'tenant_scoped' => false];
        $snapshot['actions']['create-note']['web'] = false;
        $snapshot['actions']['list-notes']['effect'] = 'write';

        Snapshot::write($snapshot);

        [$code, $output] = checkActionsCommand();

        expect($code)->toBe(1)
            ->and($output)->toContain("✗ [Snapshot] {$this->snapshot} is stale: review the change, then run php artisan actions:check --update. Added: plain-note. Removed: ghost-note. Changed: create-note, list-notes.");
    });

    it('fails a snapshot recorded before laravel/ai arrived, naming the widened action', function () {
        $this->skipUnlessAi();
        $this->usePackages(['laravel/ai' => PackageStatus::Missing]);

        checkActionsCommand(['--update' => true]);

        $this->usePackages(['laravel/ai' => PackageStatus::Installed]);

        [$code, $output] = checkActionsCommand();

        expect($code)->toBe(1)->and($output)->toContain('is stale: review the change, then run php artisan actions:check --update. Changed: create-note,');
    });

    it('fails an unreadable snapshot as stale', function () {
        File::put($this->snapshot, '{"actions": ');

        [$code, $output] = checkActionsCommand();

        expect($code)->toBe(1)->and($output)->toContain("✗ [Snapshot] {$this->snapshot} is stale: review the change, then run php artisan actions:check --update");
    });
});

describe('the names row', function () {
    it('warns only while the snapshot lists this class under the name 0.9.0-beta.3 derived, with the line that keeps it', function (string $class, array $findings) {
        writeSnapshotBeforeAcronyms($class);

        expect(inRow(findingsFor([ImportCSVNotesAction::class]), 'Names'))->toBe($findings);
    })->with([
        'that name for this class' => [ImportCSVNotesAction::class, [['warn', 'Names', RENAMED_NOTES]]],
        'that name for another class' => ['App\Actions\ImportCSVNotes', []],
    ]);

    it('warns without a snapshot, and never about a class that sets $name', function () {
        expect(inRow(findingsFor([ExportCSVNotes::class, ImportCSVNotesAction::class]), 'Names'))->toBe([['warn', 'Names', RENAMED_NOTES]]);
    });

    it('goes quiet once --update writes the new name, and --update says what it renamed and nothing else', function () {
        config(['agentic-actions.discovery.paths' => [], 'agentic-actions.discovery.classes' => [ImportCSVNotesAction::class, ExportCSVNotes::class, TracedNote::class]]);

        // ExportCSVNotes is stored under the name it still has; TracedNote is new to the snapshot.
        Snapshot::write([
            'version' => 1,
            'actions' => [
                'import-c-s-v-notes' => ['class' => ImportCSVNotesAction::class, 'effect' => 'write', 'web' => false, 'agents' => [], 'mcp' => false, 'tenant_scoped' => false],
                'export-csv-notes' => ['class' => ExportCSVNotes::class, 'effect' => 'write', 'web' => false, 'agents' => [], 'mcp' => false, 'tenant_scoped' => false],
            ],
            'agents' => [],
        ]);

        [$code, $output] = checkActionsCommand();
        [$updateCode, $update] = checkActionsCommand(['--update' => true]);
        [$afterCode, $after] = checkActionsCommand();

        expect($code)->toBe(1)
            ->and($output)->toContain("✗ [Snapshot] {$this->snapshot} is stale: review the change, then run php artisan actions:check --update. Added: import-csv-notes, traced-note. Removed: import-c-s-v-notes.")
            ->and($output)->toContain('! [Names] '.ImportCSVNotesAction::class.': its name is now [import-csv-notes]')
            ->and($updateCode)->toBe(0)
            ->and($update)->toContain('Renamed: import-c-s-v-notes to import-csv-notes.')
            ->and($update)->not->toContain('to export-csv-notes')
            ->and($update)->not->toContain('to traced-note')
            ->and($afterCode)->toBe(0)
            ->and($after)->not->toContain('[Names]');
    });
});

describe('the shared fixtures', function () {
    it('pass every row but Snapshot, with and without laravel/ai', function (PackageStatus $ai) {
        if ($ai === PackageStatus::Installed) {
            $this->skipUnlessAi();
        }

        $this->usePackages(['laravel/ai' => $ai]);

        $findings = findingsFor([], [$this->fixtures.'/Actions']);

        expect(array_filter($findings, fn (array $finding): bool => $finding[0] === 'fail'))->toBe([])
            ->and($findings)->toContain(['warn', 'Oracles', LateAuthorize::class.': rules() checks [post_id] with an exists rule, so any caller who reaches the action learns whether a matching record exists.']);
    })->with(['laravel/ai installed' => PackageStatus::Installed, 'laravel/ai missing' => PackageStatus::Missing]);
});

describe('discovery rows', function () {
    it('fails each exposure error, and an undeclared effect', function () {
        $findings = findingsFor([UndeclaredEffect::class]);

        expect(inRow($findings, 'Exposure'))->toContain(['fail', 'Exposure', UndeclaredEffect::class.': http: effect undeclared'])
            ->and(inRow($findings, 'Effect'))->toBe([['fail', 'Effect', UndeclaredEffect::class.': $effect is undeclared, so nothing remote reaches it. Declare Effect::Read, Effect::Write, Effect::Destructive or Effect::External.']]);
    });

    it('fails web named on an agentSchema() action, saying why and pointing to requiredForAgents()', function () {
        $findings = findingsFor([WebWithAgentSchema::class]);

        expect(inRow($findings, 'Exposure'))->toBe([['fail', 'Exposure', WebWithAgentSchema::class.': http: agentSchema(): schema() then holds what fromAgent() builds, such as ids an agent never saw, not what a form sends; write this route by hand, or, when agents only need more fields than the web, drop agentSchema() and name them in requiredForAgents()']]);
    });

    it('warns about a class under the paths that could not be loaded', function () {
        $findings = findingsFor([], [$this->fixtures.'/Discovery/Broken']);

        expect(inRow($findings, 'Discovery'))->toHaveCount(1)
            ->and($findings[0][0])->toBe('warn')
            ->and($findings[0][2])->toStartWith('Tests\Fixtures\Discovery\Broken\Unloadable could not be loaded: ');
    });

    it('fails two actions that share a name, and still runs the rows that need no scan', function () {
        config(['agentic-actions.tenant.model' => Team::class]);

        $findings = findingsFor([], [$this->fixtures.'/Misconfigured']);

        expect($findings)->toHaveCount(3)
            ->and($findings[0][0])->toBe('fail')
            ->and($findings[0][1])->toBe('Names')
            ->and($findings[0][2])->toEndWith('share the name or route segment [same].')
            ->and($findings[1][0])->toBe('fail')
            ->and($findings[1][1])->toBe('Tenancy')
            ->and($findings[2][0])->toBe('warn')
            ->and($findings[2][1])->toBe('Tenancy');
    });

    it('fails an action with no authorize()', function () {
        expect(inRow(findingsFor([NoAuthorize::class]), 'Authorization'))->toBe([
            ['fail', 'Authorization', NoAuthorize::class.': authorize() is missing, so every caller is denied. Add authorize(ActionContext $context), or authorize(ActionContext $context, ValidatedInput $input) to check the input.'],
        ]);
    });
});

describe('tenancy rows', function () {
    it('fails a tenant model without a membership check', function () {
        config(['agentic-actions.tenant.model' => Team::class, 'agentic-actions.tenant.scope' => TeamScope::class]);

        expect(inRow(findingsFor([CreateNote::class]), 'Tenancy'))->toBe([
            ['fail', 'Tenancy', 'tenant.model is set, but no membership check is: set tenant.membership in config/agentic-actions.php, or call Actions::membershipUsing().'],
        ]);
    });

    it('warns about a tenant model without a tenant scope, and actions:check still passes', function () {
        $this->useTeamTenancy();
        config(['agentic-actions.tenant.scope' => null, 'agentic-actions.discovery.paths' => [], 'agentic-actions.discovery.classes' => [PlainNote::class]]);

        checkActionsCommand(['--update' => true]);
        [$code, $output] = checkActionsCommand();

        expect(inRow(findingsFor([PlainNote::class]), 'Tenancy'))->toBe([
            ['warn', 'Tenancy', 'tenant.model is set, but no tenant scope is, so $context->find() and tenant-scoped datasets throw MissingContext on their first call: set tenant.scope in config/agentic-actions.php, or call Actions::scopeUsing() (https://agentic-actions.com/concepts#tenants).'],
        ])
            ->and($code)->toBe(0)
            ->and($output)->toContain('! [Tenancy] tenant.model is set, but no tenant scope is');
    });

    it('passes a tenant scope given as a class or as a scopeUsing() closure', function (bool $closure) {
        $this->useTeamTenancy();

        if ($closure) {
            config(['agentic-actions.tenant.scope' => null]);
            Actions::scopeUsing(fn (Builder $query, Model $tenant): Builder => $query->where('team_id', $tenant->getKey()));
        }

        expect(inRow(findingsFor([PlainNote::class]), 'Tenancy'))->toBe([]);
    })->with(['tenant.scope' => false, 'Actions::scopeUsing()' => true]);

    it('fails a schema() key named like the tenant', function () {
        $this->useTeamTenancy();

        expect(inRow(findingsFor([TenantKeyInSchema::class]), 'Tenancy'))->toBe([
            ['fail', 'Tenancy', TenantKeyInSchema::class.": schema() declares [team_id], which is the tenant model's foreign key, so a caller could choose the tenant. The tenant comes from the route: read it with \$context->tenant()."],
        ]);
    });

    it('fails a generated route of a tenant-scoped action with no tenant parameter in its URI', function () {
        $this->useTeamTenancy();

        $this->mountRoutes(fn () => Route::middleware('auth')->group(function () {
            Route::prefix('actions')->name('actions.')->group(fn () => $this->generatedRoute(TeamNote::class));
            Route::prefix('teams/{team}/actions')->name('teams.actions.')->group(fn () => $this->generatedRoute(TeamNote::class));
        }));

        expect(inRow(findingsFor([TeamNote::class]), 'Tenancy'))->toBe([
            ['fail', 'Tenancy', TeamNote::class.': the generated route [actions.team-note] has no {team} parameter, so the action cannot find its tenant. Mount it with Actions::routes(tenant: true) inside a group whose prefix carries {team}.'],
        ]);
    });
});

describe('toolset rows', function () {
    it('fails a #[UseToolset] toolset no action joins', function () {
        $findings = inRow(findingsFor([], [$this->fixtures.'/Actions', $this->fixtures.'/Discovery/Agents']), 'Toolsets');

        expect($findings)->toContain(['fail', 'Toolsets', 'Tests\Fixtures\Discovery\Agents\SupportDesk: #[UseToolset] names [support], which no action joins.']);
    });

    it('passes a toolset some action joins', function () {
        $this->skipUnlessAi();

        $findings = findingsFor([], [$this->fixtures.'/Actions', $this->fixtures.'/Discovery/Agents', $this->fixtures.'/Discovery/Toolsets']);

        expect(inRow($findings, 'Toolsets'))->toBe([]);
    });

    it('warns about a toolset named in #[Expose(agents: …)] that no agent uses', function () {
        $this->skipUnlessAi();

        $findings = inRow(findingsFor([], [$this->fixtures.'/Actions', $this->fixtures.'/Discovery/Toolsets']), 'Toolsets');

        expect($findings)->toBe([
            ['warn', 'Toolsets', 'Tests\Fixtures\Discovery\Toolsets\StaffNote: #[Expose(agents: …)] names the [support] toolset, which no agent uses.'],
            ['warn', 'Toolsets', 'Tests\Fixtures\Discovery\Toolsets\SupportNote: #[Expose(agents: …)] names the [support] toolset, which no agent uses.'],
        ]);
    });

    it('warns about an agent whose toolsets together hold more actions than agents.max_tools, leaving its deferred toolsets out', function () {
        $this->skipUnlessAi();

        config(['agentic-actions.agents.max_tools' => 2]);

        // Each toolset holds 2 actions. ViewsAgent loads views and default; DeferringDesk loads default and defers support.
        expect(inRow(findingsFor([CreateNote::class, ListNotes::class, PostsByStatus::class, GuardedPosts::class, SupportNote::class, ViewsAgent::class, DeferringDesk::class]), 'Toolsets'))->toBe([
            ['warn', 'Toolsets', ViewsAgent::class.': its #[UseToolset] toolsets hold 4 actions, all loaded on every step, more than agents.max_tools (2). Move the toolsets it needs only sometimes to #[DeferToolset], or raise the limit (https://agentic-actions.com/copilot#many-actions).'],
        ]);
    });

    it('passes agents that defer toolsets some action joins, one of them loading none', function () {
        $this->skipUnlessAi();

        $findings = findingsFor([], [$this->fixtures.'/Actions', $this->fixtures.'/Discovery/Toolsets', $this->fixtures.'/Discovery/Deferring']);

        expect(inRow($findings, 'Toolsets'))->toBe([]);
    });

    it('fails a #[DeferToolset] toolset no action joins, and warns about one #[UseToolset] names too', function () {
        $this->skipUnlessAi();

        expect(inRow(findingsFor([CreateNote::class, MisnamedDeferral::class]), 'Toolsets'))->toBe([
            ['fail', 'Toolsets', MisnamedDeferral::class.': #[DeferToolset] names [archive], which no action joins.'],
            ['warn', 'Toolsets', MisnamedDeferral::class.': #[UseToolset] and #[DeferToolset] both name [default], so it loads those actions on every step and never defers them. Name each toolset in one of them.'],
        ]);
    });

    it('passes an agent whose own tools() calls deferredActionTools(), and warns about one whose own tools() never does', function () {
        $this->skipUnlessAi();

        expect(inRow(findingsFor([CreateNote::class, NoteStats::class, OwnGroupAgent::class, DroppedGroupAgent::class]), 'Toolsets'))->toBe([
            ['warn', 'Toolsets', DroppedGroupAgent::class.': its own tools() replaces the one InteractsWithActions gives it, and its source calls neither $this->deferredActionTools() nor the trait\'s tools(), so its #[DeferToolset] toolsets\' actions may never reach the model. Delete the tools() it declares, or put them in a tool-search group in it: return [new ToolSearch([...$this->deferredActionTools(), ...]), ...$this->actionTools()].'],
        ]);
    });

    it('warns about an agent whose own tools() replaces the trait\'s and never calls actionTools()', function () {
        $this->skipUnlessAi();

        expect(inRow(findingsFor([CreateNote::class, OwnToolsAgent::class]), 'Toolsets'))->toBe([
            ['warn', 'Toolsets', OwnToolsAgent::class.': its own tools() replaces the one InteractsWithActions gives it, and its source calls neither $this->actionTools() nor the trait\'s tools(), so its toolsets\' actions may never reach the model. Delete the tools() it declares, or merge the package\'s tools into it: return [...$this->actionTools(), ...].'],
        ]);
    });

    it('passes an agent on the trait\'s tools(), and one whose own tools() spreads actionTools(), a parent\'s tools() or the trait\'s tools() under an alias', function () {
        $this->skipUnlessAi();

        expect(inRow(findingsFor([CreateNote::class, NotesAgent::class, MixedAgent::class, ParentToolsAgent::class, AliasedToolsAgent::class]), 'Toolsets'))->toBe([]);
    });

    it('fails an agent on the trait that does not implement HasTools', function () {
        $this->skipUnlessAi();

        expect(inRow(findingsFor([CreateNote::class, NoHasToolsAgent::class]), 'Toolsets'))->toBe([
            ['fail', 'Toolsets', NoHasToolsAgent::class.': it uses InteractsWithActions but does not implement Laravel\\Ai\\Contracts\\HasTools, so laravel/ai never asks it for its tools and none of its toolsets\' actions reach the model. Add implements HasTools to the class.'],
        ]);
    });

    it('warns about an agent carrying #[UseToolset] without InteractsWithActions', function () {
        $this->skipUnlessAi();

        expect(inRow(findingsFor([CreateNote::class, TraitlessToolsetAgent::class]), 'Toolsets'))->toBe([
            ['warn', 'Toolsets', TraitlessToolsetAgent::class.': it carries #[UseToolset] but does not use InteractsWithActions, which turns its toolsets into tools, so the attribute alone gives it none of its toolsets\' actions. Add use InteractsWithActions; and an actionContext() (https://agentic-actions.com/copilot#the-server).'],
        ]);
    });
});

describe('tool search rows', function () {
    it('warns about an agent that caches its tool definitions and loads no toolset', function () {
        $this->skipUnlessAi();

        expect(inRow(findingsFor([CreateNote::class, SupportNote::class, CachedSearchOnly::class, SearchDesk::class]), 'Tool search'))->toBe([
            ...($this->laravelAiBefore('1.1.0') ? [['warn', 'Tool search', '#[DeferToolset] on ['.CachedSearchOnly::class.', '.SearchDesk::class.'] needs laravel/ai 1.1 or later: with the version installed, the tools() of InteractsWithActions sends their deferred toolsets as ordinary tools on every step, and a tool-search group an agent\'s own tools() builds fails on a provider that does not search tools. Run composer require laravel/ai:^1.1.']] : []),
            ['warn', 'Tool search', CachedSearchOnly::class.': it carries #[CacheToolDefinitions] but no #[UseToolset], so the tools() of InteractsWithActions sends its deferred toolsets as ordinary tools on every step, keeping the cache mark off a deferred tool, and it defers nothing. An own tools() that sends the tool-search group last puts the mark on a deferred tool, which Anthropic refuses. Load the actions it uses most with #[UseToolset], or remove #[CacheToolDefinitions].'],
        ]);
    });

    it('warns that #[DeferToolset] needs laravel/ai 1.1, only while an older one is installed', function () {
        $this->skipUnlessAi();

        $findings = inRow(findingsFor([CreateNote::class, SupportNote::class, DeferringDesk::class, SearchDesk::class]), 'Tool search');

        expect($findings)->toBe($this->laravelAiBefore('1.1.0') ? [
            ['warn', 'Tool search', '#[DeferToolset] on ['.DeferringDesk::class.', '.SearchDesk::class.'] needs laravel/ai 1.1 or later: with the version installed, the tools() of InteractsWithActions sends their deferred toolsets as ordinary tools on every step, and a tool-search group an agent\'s own tools() builds fails on a provider that does not search tools. Run composer require laravel/ai:^1.1.'],
        ] : []);
    });

    it('says nothing about laravel/ai 1.1 while laravel/ai is missing', function () {
        $this->usePackages(['laravel/ai' => PackageStatus::Missing]);

        expect(inRow(findingsFor([CreateNote::class, DeferringDesk::class, SearchDesk::class]), 'Tool search'))->toBe([]);
    });
});

describe('route rows', function () {
    it('fails an action with a generated route and a hand-written one', function () {
        $this->mountRoutes(function () {
            Route::middleware('auth')->group(fn () => $this->generatedRoute(CreateNote::class));
            Route::post('notes', CreateNote::class)->name('notes.store');
        });

        expect(inRow(findingsFor([CreateNote::class]), 'Routes'))->toBe([
            ['fail', 'Routes', CreateNote::class.' has a generated route and a hand-written one [notes.store]: keep one.'],
        ]);
    });

    it('fails cached routes that no longer match the actions on disk', function () {
        // What routesAreCached() memoizes once it has seen a route cache file.
        $this->app->instance('routes.cached', true);

        try {
            $this->mountRoutes(fn () => Route::middleware('auth')->group(function () {
                $this->generatedRoute(CreateNote::class);
                $this->generatedRoute(PlainNote::class);
            }));

            $findings = inRow(findingsFor([CreateNote::class, ListNotes::class, PlainNote::class]), 'Routes');
        } finally {
            $this->app->instance('routes.cached', false);
        }

        expect($this->app->routesAreCached())->toBeFalse()
            ->and($findings)->toBe([
                ['fail', 'Routes', 'The cached route [plain-note] serves '.PlainNote::class.', which the actions on disk no longer open on the web: run php artisan route:cache again.'],
            ]);
    });

    it('warns about a generated route outside any auth middleware', function () {
        $this->mountRoutes(function () {
            Route::middleware('web')->prefix('open')->name('open.')->group(fn () => $this->generatedRoute(CreateNote::class));
            Route::middleware('auth')->prefix('web')->name('web.')->group(fn () => $this->generatedRoute(CreateNote::class));
            Route::middleware('auth:sanctum')->prefix('api')->name('api.')->group(fn () => $this->generatedRoute(CreateNote::class));
            Route::middleware(Authenticate::class.':web')->prefix('class')->name('class.')->group(fn () => $this->generatedRoute(CreateNote::class));
        });

        expect(inRow(findingsFor([CreateNote::class]), 'Auth group'))->toBe([
            ['warn', 'Auth group', "The generated route [open.create-note] has no auth middleware. It still refuses guests, but mount Actions::routes() inside your own auth group, such as Route::middleware('auth')."],
        ]);
    });

    it('reads auth through a middleware group of the app\'s own', function () {
        app('router')->middlewareGroup('signed-in', ['web', 'auth']);

        $this->mountRoutes(fn () => Route::middleware('signed-in')->group(fn () => $this->generatedRoute(CreateNote::class)));

        expect(inRow(findingsFor([CreateNote::class]), 'Auth group'))->toBe([]);
    });
});

describe('agent rows', function () {
    beforeEach(function () {
        $this->skipUnlessAi();
    });

    it('fails a forbidden key offered to agents, naming the pattern and the recipe', function () {
        expect(inRow(findingsFor([ForbiddenSecret::class]), 'Model input'))->toBe([
            ['fail', 'Model input', ForbiddenSecret::class.': agents cannot be offered input [client_secret]: it matches agents.forbidden_keys pattern "*secret*". Remove the key from schema(), or follow '.STRICT_RECIPE],
        ]);
    });

    it('fails a key that is a route parameter of the action', function () {
        $this->mountRoutes(fn () => Route::post('notes/{title}', CreateNote::class)->name('notes.titled'));

        expect(inRow(findingsFor([CreateNote::class]), 'Model input'))->toBe([
            ['fail', 'Model input', CreateNote::class.': agents cannot be offered input [title]: it is a route parameter of notes.titled. Remove the key from schema(), or follow '.STRICT_RECIPE],
        ]);
    });

    it('fails a rules() key that schema() does not declare', function () {
        expect(inRow(findingsFor([RulesOnlyAgentKey::class]), 'Model input'))->toBe([
            ['fail', 'Model input', RulesOnlyAgentKey::class.': rules() checks [team_id], which schema() does not declare, so agents can never send it. Declare it in schema(), drop the rule, or follow '.STRICT_RECIPE],
        ]);
    });

    it('fails an output key agents may never receive', function () {
        config(['agentic-actions.agents.forbidden_output_keys' => ['title']]);

        expect(inRow(findingsFor([CreateNote::class]), 'Model output'))->toBe([
            ['fail', 'Model output', CreateNote::class.': agents cannot receive output [title]: it matches agents.forbidden_output_keys. Remove the key from outputSchema().'],
        ]);
    });

    it('fails an id offered to agents without an input-aware authorize()', function () {
        expect(inRow(findingsFor([IdEarlyAuthorize::class]), 'Ids'))->toBe([
            ['fail', 'Ids', IdEarlyAuthorize::class.': agents are offered [post_id], which looks like an id, and authorize() does not take ValidatedInput, so the record is never checked before handle(). Check it in authorize(ActionContext $context, ValidatedInput $input), or follow '.STRICT_RECIPE],
        ]);
    });

    it('passes an id offered to agents when authorize() takes a ValidatedInput that may be null: it also runs after validation', function () {
        expect(inRow(findingsFor([TwoStepAuthorize::class]), 'Ids'))->toBe([]);
    });

    it('fails an unscoped exists rule on an id, and passes a scoped one', function () {
        $findings = findingsFor([IdUnscopedExists::class, IdScopedExists::class]);

        expect(inRow($findings, 'Ids'))->toBe([
            ['fail', 'Ids', IdUnscopedExists::class.': rules() checks [post_id] with an unscoped exists rule, which tells any caller whether a record exists in any tenant. Scope it to the actor or tenant (Rule::exists(...)->where(...)), or follow '.STRICT_RECIPE],
        ])
            ->and(inRow($findings, 'Oracles'))->toBe([
                ['warn', 'Oracles', IdScopedExists::class.': rules() checks [post_id] with an exists rule, so any caller who reaches the action learns whether a matching record exists.'],
            ]);
    });

    it('fails fromAgent() in front of an input-taking authorize() without shouldRegister()', function () {
        expect(inRow(findingsFor([OrderWithoutShouldRegister::class]), 'Order'))->toBe([
            ['fail', 'Order', OrderWithoutShouldRegister::class.': fromAgent() runs before authorize(), which takes ValidatedInput, and shouldRegister() is not overridden, so any caller who reaches the tool runs fromAgent() unchecked. Override shouldRegister(), or let authorize() take ?ValidatedInput $input = null and check the caller when $input is null, refusing everyone who may not use the action: that call runs before fromAgent(), and returning true there checks no one.'],
        ]);
    });

    it('passes fromAgent() in front of an authorize() whose input may be null: it also runs before the input', function () {
        expect(inRow(findingsFor([OrderWithTwoStepAuthorize::class]), 'Order'))->toBe([]);
    });

    it('fails a file field in an action agents are offered, also behind an agentSchema() without it', function (string $class) {
        expect(inRow(findingsFor([$class]), 'Schema'))->toBe([
            ['fail', 'Schema', $class.': agents cannot send the file field [attachment]. Keep the action on the web with #[Expose(web: true)], and give agents another action without the file, following the "File uploads" recipe (https://agentic-actions.com/recipes#file-uploads).'],
        ]);
    })->with([
        'offered to agents' => FileForAgents::class,
        'behind an agentSchema() without it' => FileBehindAgentSchema::class,
    ]);

    it('warns about Laravel 13\'s #[Middleware] on an agent-exposed class', function () {
        if (! class_exists(Middleware::class)) {
            $this->markTestSkipped('Laravel 12 has no controller attributes.');
        }

        expect(inRow(findingsFor([HttpOnlyAttributes::class]), 'HTTP-only'))->toBe([
            ['warn', 'HTTP-only', HttpOnlyAttributes::class.': #[Middleware] runs on HTTP only, so agents never pass through it. Check the same thing in authorize() or shouldRegister().'],
        ]);
    });
});

// Outside the agent rows, whose skipUnlessAi() would keep it from the cell without laravel/ai.
describe('model rows without laravel/ai', function () {
    it('runs the model rows for an action MCP opens, while laravel/ai is missing', function () {
        $this->usePackages(['laravel/ai' => PackageStatus::Missing]);

        $findings = findingsFor([ForbiddenSecret::class, IdEarlyAuthorize::class, HttpOnlyAttributes::class]);

        // Laravel 12 has no #[Middleware], so the HTTP-only row has nothing to name there.
        expect(inRow($findings, 'Model input'))->toHaveCount(1)
            ->and(inRow($findings, 'Ids'))->toHaveCount(1)
            ->and(inRow($findings, 'HTTP-only'))->toHaveCount(class_exists(Middleware::class) ? 1 : 0);
    });
});

describe('schema rows', function () {
    it('fails a non-empty outputSchema() with no required key', function () {
        expect(inRow(findingsFor([EmptyRequiredOutput::class]), 'Output'))->toBe([
            ['fail', 'Output', EmptyRequiredOutput::class.': outputSchema() marks no key required, so a caller cannot rely on any key being there. Mark the keys handle() always returns with required().'],
        ]);
    });

    it('fails a schema the rule compiler refuses', function () {
        $findings = inRow(findingsFor([UnsupportedUnion::class]), 'Schema');

        expect($findings)->toHaveCount(1)
            ->and($findings[0][0])->toBe('fail')
            ->and($findings[0][2])->toStartWith(UnsupportedUnion::class.': schema(): [reference] ');
    });

    it('warns once when rules() needs a context, and skips the rows that read it', function () {
        expect(findingsFor([RulesNeedActor::class]))->toBe([
            ['warn', 'Oracles', RulesNeedActor::class.': rules() needs a context; skipped'],
        ]);
    });
});

describe('other rows', function () {
    it('warns when the installed npm client\'s major.minor differs from the PHP package\'s', function (string $php, string $npm, bool $warns) {
        $this->usePackages(['agentic-actions/laravel' => $php]);

        $file = base_path('node_modules/@agentic-actions/client/package.json');
        $existed = is_dir(base_path('node_modules'));

        File::ensureDirectoryExists(dirname($file));
        File::put($file, json_encode(['name' => '@agentic-actions/client', 'version' => $npm]));

        try {
            $findings = inRow(findingsFor([CreateNote::class]), 'npm');
        } finally {
            File::deleteDirectory($existed ? base_path('node_modules/@agentic-actions') : base_path('node_modules'));
        }

        expect($findings)->toBe($warns
            ? [['warn', 'npm', "@agentic-actions/client {$npm} is installed, but agentic-actions/laravel is {$php}: run npm install to update the client."]]
            : []);
    })->with([
        'a newer minor' => ['0.1.0', '0.2.0', true],
        'the same minor' => ['0.1.0', '0.1.3', false],
        'a dev-main checkout' => ['dev-main', '0.2.0', false],
    ]);

    it('has no npm row without an installed client', function () {
        expect(inRow(findingsFor([CreateNote::class]), 'npm'))->toBe([]);
    });

    it('requires a manifest that matches the scan with --production', function (array $classes) {
        config(['agentic-actions.discovery.paths' => [], 'agentic-actions.discovery.classes' => $classes]);

        $missing = inRow(findingsFor($classes, [], production: true), 'Manifest');

        $this->artisan('actions:cache')->assertSuccessful();

        $fresh = inRow(findingsFor($classes, [], production: true), 'Manifest');
        $without = inRow(findingsFor($classes), 'Manifest');
        $differs = inRow(findingsFor([...$classes, ListNotes::class], [], production: true), 'Manifest');

        expect($missing)->toBe([['fail', 'Manifest', 'The actions manifest is missing: run php artisan optimize, or actions:cache, on deploy.']])
            ->and($fresh)->toBe([])
            ->and($without)->toBe([])
            ->and($differs)->toBe([['fail', 'Manifest', 'The actions manifest differs from the actions on disk: run php artisan actions:cache.']]);
    })->with([
        'an action' => [[CreateNote::class]],
        'agents that defer toolsets' => [[CreateNote::class, DeferringDesk::class, SearchDesk::class]],
    ]);
});

describe('the MCP confirm and never rows', function () {
    it('fails mcp: \'confirm\' on a Read, and passes it on a Destructive action', function () {
        expect(inRow(findingsFor([ConfirmDeletePost::class, ConfirmRead::class]), 'Exposure'))->toBe([
            ['fail', 'Exposure', ConfirmRead::class.': mcp: mcp: \'confirm\' is for a Destructive or External action; a read action takes mcp: true'],
        ]);
    });

    it('fails a confirmed action whose input declares the confirm argument, and passes one that does not', function () {
        expect(inRow(findingsFor([ConfirmDeletePost::class, ConfirmShadowed::class]), 'MCP confirm'))->toBe([
            ['fail', 'MCP confirm', ConfirmShadowed::class.': MCP confirms each of its calls with a code in the "confirm" argument, which its agent input also declares, so MCP clients cannot send that field. Rename the field.'],
        ]);
    });

    it('fails a confirmed action\'s card that cannot say what an MCP call acts on, and passes a full one', function () {
        $offered = ConfirmShadowed::class.': MCP clients are offered [confirm], and a person confirms this action on a card, but ';

        expect(inRow(findingsFor([ConfirmDeletePost::class, ConfirmShadowed::class]), 'Summary'))->toBe([
            ['fail', 'Summary', $offered.'approvalSummary() is not written, so the card cannot say what the call acts on. Build it from the validated input and the record authorize() allowed (https://agentic-actions.com/copilot#confirmations).'],
            ['fail', 'Summary', $offered.'authorize() does not take ValidatedInput, so the card could show a record the person may not read. Check it in authorize(ActionContext $context, ValidatedInput $input).'],
        ]);
    });

    it('fails an mcp.never entry that names an action whose #[Expose] names mcp, or no action, and passes one under a bare #[Expose]', function () {
        config(['agentic-actions.mcp.never' => ['confirm-delete-post', McpTeamRead::class, 'remove-every-post']]);

        expect(inRow(findingsFor([ConfirmDeletePost::class, McpTeamRead::class]), 'MCP never'))->toEqualCanonicalizing([
            ['fail', 'MCP never', ConfirmDeletePost::class.': its #[Expose] names mcp, but agentic-actions.mcp.never names it, so MCP never serves it. Remove mcp from its #[Expose], or remove it from mcp.never.'],
            ['fail', 'MCP never', 'agentic-actions.mcp.never names [remove-every-post], which is no discovered action\'s name or class, so it keeps nothing off MCP. Fix the name, or remove it.'],
        ]);
    });
});

describe('the effect row', function () {
    it('fails $additive on any effect but Write, and passes it on a Write', function () {
        // In the scan's order, by action name.
        expect(inRow(findingsFor([McpAddPost::class, AdditiveRead::class, AdditiveDelete::class, AdditiveInvite::class]), 'Effect'))->toBe([
            ['fail', 'Effect', AdditiveDelete::class.': $additive is set, but its effect is destructive, and only a Write can be additive: it tells MCP clients that the action only creates, adds or duplicates. Remove $additive.'],
            ['fail', 'Effect', AdditiveInvite::class.': $additive is set, but its effect is external, and only a Write can be additive: it tells MCP clients that the action only creates, adds or duplicates. Remove $additive.'],
            ['fail', 'Effect', AdditiveRead::class.': $additive is set, but its effect is read, and only a Write can be additive: it tells MCP clients that the action only creates, adds or duplicates. Remove $additive.'],
        ]);
    });
});

describe('the initialize row', function () {
    it('fails $initializes that adds no rows, warns about a Read\'s initialize() the package never calls, and passes a Read with both and a Write with its own initialize()', function () {
        // In the scan's order, by action name.
        expect(inRow(findingsFor([ShowShareLink::class, InitializingWrite::class, InitializingDataset::class, InitializesWithoutMethod::class, OwnInitialize::class, OwnInitializeOnWrite::class]), 'Initialize'))->toBe([
            ['fail', 'Initialize', InitializesWithoutMethod::class.': $initializes lists [share_links], but the class declares no public initialize(), so the rows are never added. Declare initialize(ActionContext $context), which adds them before handle() reads them.'],
            ['fail', 'Initialize', InitializingDataset::class.': $initializes lists [share_links], but a dataset\'s call is generated, so initialize() never runs on it. Remove $initializes, and create the rows with the record they belong to.'],
            ['fail', 'Initialize', InitializingWrite::class.': $initializes lists [share_links], but its effect is write, and only a Read runs initialize(). Declare Effect::Read if the action only shows the rows it adds, or remove $initializes and add them in handle().'],
            ['warn', 'Initialize', OwnInitialize::class.': it declares initialize(), but $initializes lists no table, so the package never calls it. List the tables it adds rows to in $initializes, or rename it if it is a method of your own.'],
        ]);
    });
});

describe('the command', function () {
    it('prints failures and warnings with their rows, and exits 1 on any failure', function () {
        config(['agentic-actions.discovery.paths' => [], 'agentic-actions.discovery.classes' => [NoAuthorize::class, IdScopedExists::class]]);

        checkActionsCommand(['--update' => true]);

        [$code, $output] = checkActionsCommand();

        expect($code)->toBe(1)
            ->and($output)->toContain(
                '  ✗ [Authorization] '.NoAuthorize::class.': authorize() is missing',
                '  ! [Oracles] '.IdScopedExists::class.': rules() checks [post_id]',
                '1 failure, 1 warning.',
            );
    });

    it('exits 0 with warnings only', function () {
        checkActionsCommand(['--update' => true]);

        [$code, $output] = checkActionsCommand();

        expect($code)->toBe(0)
            ->and($output)->toContain('! [Oracles] '.LateAuthorize::class)
            ->and($output)->toContain('Every check passed, with 1 warning.');
    });

    it('fails without a manifest with --production', function () {
        checkActionsCommand(['--update' => true]);

        [$code, $output] = checkActionsCommand(['--production' => true]);

        expect($code)->toBe(1)->and($output)->toContain('✗ [Manifest] The actions manifest is missing');
    });

    it('writes nothing with --update when two actions share a name', function () {
        config(['agentic-actions.discovery.paths' => [$this->fixtures.'/Misconfigured']]);

        [$code, $output] = checkActionsCommand(['--update' => true]);

        expect($code)->toBe(1)
            ->and($this->snapshot)->not->toBeFile()
            ->and($output)->toContain('The snapshot was not written', '✗ [Names]');
    });
});

describe('tables & datasets', function () {
    beforeEach(function () {
        BadColumns::$columns = null;
    });

    it('reports columns a table cannot show, with their message, and the other rows still run', function (Closure $columns, string $message) {
        BadColumns::$columns = $columns;

        $findings = findingsFor([BadColumns::class]);

        expect(inRow($findings, 'Tables & datasets'))->toBe([['fail', 'Tables & datasets', BadColumns::class.': '.$message]])
            ->and(inRow($findings, 'Model output'))->toBe([]);
    })->with([
        'a key that is not snake case' => [fn (): array => [Column::text('Title', 'Title')], 'The column key [Title] must be 1 to 64 lower-case letters, digits or underscores, starting with a letter.'],
        'a key given twice' => [fn (): array => [Column::text('title', 'Title'), Column::integer('title', 'Words')], 'columns() declares the key [title] twice.'],
        'a currency that is not ISO 4217' => [fn (): array => [Column::money('price', 'Price', 'dollars')], 'The column [price] has the currency [dollars]: give its ISO 4217 code, three upper-case letters such as USD.'],
        'a label skipped by naming the currency, which PHP refuses' => [fn (): array => [Column::money('price', currency: 'USD')], Column::class.'::money(): Argument #2 ($label) not passed.'],
    ]);

    it('fails a ShowsTable action that is not a Read, and passes a table that is', function () {
        expect(inRow(findingsFor([WriteWithTable::class, PostStats::class]), 'Tables & datasets'))->toBe([
            ['fail', 'Tables & datasets', WriteWithTable::class.': it implements ShowsTable, but its effect is write, so it shows no table: a table is a Read action\'s. Declare Effect::Read, or remove ShowsTable.'],
        ]);
    });

    it('reads a table\'s column keys against agents.forbidden_output_keys', function () {
        config(['agentic-actions.agents.forbidden_output_keys' => ['author']]);

        expect(inRow(findingsFor([PostStats::class]), 'Model output'))->toBe([
            ['fail', 'Model output', PostStats::class.': agents cannot receive output [author]: it matches agents.forbidden_output_keys. Remove the column from columns().'],
        ]);
    });

    it('never reads a table\'s own keys against agents.forbidden_output_keys', function () {
        config(['agentic-actions.agents.forbidden_output_keys' => ['*key*', 'label', 'type', 'columns', 'rows', 'chart', 'caption', 'truncated']]);

        expect(inRow(findingsFor([PostStats::class]), 'Model output'))->toBe([]);
    });
});
