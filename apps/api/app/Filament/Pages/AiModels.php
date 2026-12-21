<?php

namespace App\Filament\Pages;

use App\Models\AiModelChain;
use App\Models\User;
use App\Services\AI\Contracts\AnalysisEngine;
use App\Services\AI\CuratedModels;
use App\Services\AI\LocalEngine;
use App\Services\AI\RoutingChain;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Locked;

/**
 * Where an admin chooses which AI models analyse shared videos, and in which
 * order, so a failing one can be rotated out without a deploy. A saved order
 * applies to the next video (RoutingChain is read on every run). Models are
 * chosen here for everyone: the app offers users no choice.
 *
 * @property-read Schema $form
 */
class AiModels extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    protected static string|\UnitEnum|null $navigationGroup = 'Pipeline';

    protected static ?string $navigationLabel = 'AI models';

    protected static ?string $title = 'AI models';

    protected static ?string $slug = 'ai-models';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** The change the form was filled from, so a save cannot undo one made since. */
    #[Locked]
    public ?int $loadedChangeId = null;

    private ?AiModelChain $change = null;

    /** A failed probe is never cached by the client, and one costs up to its 2 s timeout. */
    private ?bool $localHealthy = null;

    /** On top of the panel's own gate: Filament runs it on mount and on every Livewire update. */
    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->canAccessPanel(Filament::getCurrentOrDefaultPanel());
    }

    public function mount(): void
    {
        $this->fillForm();
    }

    public function form(Schema $schema): Schema
    {
        $options = $this->options();

        return $schema->statePath('data')->components([
            Section::make('Order')
                ->description('Each video goes to the first model. The next one runs only if the one before it fails or is unsure of its answer. Changes apply when you press Save order.')
                ->schema([
                    Repeater::make('steps')
                        ->hiddenLabel()
                        ->simple(
                            Select::make('step')
                                ->label('Model')
                                ->hiddenLabel()
                                ->native(false) // wraps: the reason a model cannot run is the end of the label
                                ->options($options)
                                ->required()
                                ->disableOptionsWhenSelectedInSiblingRepeaterItems()
                                ->validationMessages(['distinct' => 'This model is already in the list.']),
                        )
                        ->minItems(1)
                        ->maxItems(count($options))
                        ->reorderableWithButtons()
                        ->addActionLabel('Add a model')
                        ->validationMessages(['min' => 'Keep at least one model, or no video can be analysed.'])
                        ->helperText(fn (): string => $this->limits()),
                ]),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([
                        Action::make('save')->label('Save order')->submit('save'),
                    ]),
                ]),
        ]);
    }

    public function getSubheading(): string
    {
        $change = $this->change();
        if ($change === null) {
            return 'In use: the order from the server configuration.';
        }

        $by = 'by '.($change->setBy->username ?? 'a deleted account')." on {$change->created_at->utc()->format('j M Y, H:i')} UTC";

        return match (true) {
            $change->steps === null => "In use: the order from the server configuration, restored {$by}.",
            app(CuratedModels::class)->known($change->steps) === [] => "In use: the order from the server configuration. No model of the order saved {$by} is available any more.",
            default => "In use: the order saved {$by}. It replaces the server configuration.",
        };
    }

    public function save(): void
    {
        /** @var non-empty-list<string> $steps the form requires one */
        $steps = array_values($this->form->getState()['steps']);

        if ($this->changedSinceLoaded()) {
            return;
        }

        // A repeated save is not a rotation: recording it would restart the fallback rate.
        if ($steps === app(RoutingChain::class)->stepsAfter($this->change())) {
            Notification::make()->info()->title('Nothing to save: this order is already in use')->send();

            return;
        }

        // A list whose every step is skipped fails every share from here on.
        if (array_filter($steps, fn (string $step): bool => $this->problem($step) === null) === []) {
            $this->addError('data.steps', 'None of these models can run right now, so no video would be analysed. Add one that can.');

            return;
        }

        app(RoutingChain::class)->save($steps, $this->admin());
        $this->fillForm();
        Notification::make()->success()->title('Order saved')->body('It applies from the next video.')->send();
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('useServerOrder')
                ->label('Use the server order')
                ->color('gray')
                ->visible(fn (): bool => $this->change()?->steps !== null)
                ->requiresConfirmation()
                ->modalDescription(fn (): string => 'The order becomes: '.implode(', ', array_map(
                    $this->name(...),
                    app(CuratedModels::class)->chain(),
                )).'.')
                ->action(function (): void {
                    if ($this->changedSinceLoaded()) {
                        return;
                    }

                    app(RoutingChain::class)->restoreServerOrder($this->admin());
                    $this->fillForm();
                    Notification::make()->success()->title('Server order restored')->send();
                }),
        ];
    }

    private function admin(): User
    {
        /** @var User $admin canAccess() ran on this request */
        $admin = auth()->user();

        return $admin;
    }

    /** Whether another admin changed the order since this page read it; if so, shows theirs and says so. */
    private function changedSinceLoaded(): bool
    {
        if ($this->change()?->id === $this->loadedChangeId) {
            return false;
        }

        $this->fillForm();
        Notification::make()->warning()->title('Not saved: the order changed while this page was open')
            ->body('The list now shows the order in use. Make your change again.')->send();

        return true;
    }

    private function fillForm(): void
    {
        $this->change = app(RoutingChain::class)->lastChange();
        $this->loadedChangeId = $this->change?->id;
        $this->form->fill(['steps' => app(RoutingChain::class)->stepsAfter($this->change)]);
    }

    /** Read once per request; fillForm() refreshes it after a save. */
    private function change(): ?AiModelChain
    {
        return $this->change ??= app(RoutingChain::class)->lastChange();
    }

    /** @return array<string, string> step => name, price and what stops it from running */
    private function options(): array
    {
        $curated = app(CuratedModels::class);

        return collect([...array_column($curated->all(), 'id'), CuratedModels::LOCAL])
            ->mapWithKeys(function (string $step) use ($curated): array {
                $price = $step === CuratedModels::LOCAL ? 'free' : 'about $'.number_format($curated->typicalRunCost($step), 3).' per video';
                $problem = $this->problem($step);

                return [$step => $this->name($step).", {$price}".($problem === null ? '' : " ({$problem})")];
            })
            ->all();
    }

    private function name(string $step): string
    {
        return $step === CuratedModels::LOCAL
            ? 'Our own server (Ollama)'
            : (string) (app(CuratedModels::class)->find($step)['display_name'] ?? $step);
    }

    /** Why the router would skip this step on every video, or null when it can run. */
    private function problem(string $step): ?string
    {
        $curated = app(CuratedModels::class);

        return match (true) {
            $step === CuratedModels::LOCAL => ($this->localHealthy ??= app(LocalEngine::class)->isHealthy()) ? null : 'not responding',
            ! app(AnalysisEngine::class)->isHealthy() => 'no API key',
            ! $curated->fitsRunCap($step, $curated->typicalRunCost($step)) => 'over the limit per video',
            $curated->typicalRunCost($step) > (float) config('ai.daily_user_budget') => 'over the daily limit per user',
            default => null,
        };
    }

    private function limits(): string
    {
        return sprintf(
            'Limits: $%s per video on one model and $%s per user a day; a model that would pass one is skipped. '
            .'Outside this order: tag translation uses the cheapest hosted model, and a video that a Claude model declines may be answered by another Claude model.',
            number_format((float) config('ai.max_cost_per_run'), 2),
            number_format((float) config('ai.daily_user_budget'), 2),
        );
    }
}
