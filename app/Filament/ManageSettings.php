<?php

namespace App\Filament;

use App\Models\Settings;
use App\Questions\DailyLimit;
use App\Questions\ModelSpending;
use App\Questions\OpenAiKey;
use App\Telegram\BotAccount;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Size;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * The bot, the language model, what it costs and where the technical letters go.
 * The keys are changed in windows of their own, the rest is saved with the button below.
 *
 * @property-read Schema $form
 */
class ManageSettings extends Page
{
    protected static ?string $slug = 'settings';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    // Below the other sections, the admins included
    protected static ?int $navigationSort = 200;

    /** The beginning of a token: the number of the bot, anyone can see it in Telegram */
    private const string BOT_ID = '/^\d+:/';

    /** The beginning of a key. Only the known kinds: in an old key the secret part starts right after "sk-" */
    private const string KEY_KIND = '/^sk-((proj|svcacct|admin)-)?/';

    /** @var array<string, mixed>|null What is typed in the form */
    public ?array $data = [];

    public function mount(): void
    {
        $this->fillForm();
    }

    public function save(): void
    {
        ['daily_limit' => $limit, 'technical_email' => $email] = $this->form->getState();

        $settings = Settings::current()->fill([
            'daily_limit_cents' => (int) round($limit * 100),
            'technical_email' => $email,
        ]);
        $isChanged = $settings->isDirty(['daily_limit_cents', 'technical_email']);
        $settings->save();

        $this->fillForm();
        $this->notify($isChanged ? 'saved' : 'nothing_to_save', $isChanged ? 'success' : 'info');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Section::make(__('admin.settings.bot.title'))
                ->description(fn (BotAccount $bot): ?string => filled($bot->username()) ? (string) __('admin.settings.bot.now', ['name' => $bot->username()]) : null)
                ->schema([
                    $this->secretEntry('bot_token', app(BotAccount::class)->token(...), self::BOT_ID, 'bot.none')
                        ->label(__('admin.settings.bot.token'))
                        ->suffixAction($this->editBot()),
                ]),
            Section::make(__('admin.settings.model.title'))
                ->description(__('admin.settings.model.uses', ['model' => config('ai.model')]))
                ->schema([
                    $this->secretEntry('openai_key', app(OpenAiKey::class)->current(...), self::KEY_KIND, 'model.no_key')
                        ->label(__('admin.settings.model.key'))
                        ->suffixAction($this->editKey()),
                ]),
            Section::make(__('admin.settings.spending.title'))
                ->description(fn (DailyLimit $limit): ?string => $limit->isReached() ? (string) __('admin.settings.spending.reached') : null)
                ->columns(2)
                ->schema([
                    TextEntry::make('today')
                        ->label(__('admin.settings.spending.today'))
                        ->color(fn (DailyLimit $limit): ?string => $limit->isReached() ? 'danger' : null)
                        ->state(fn (): string => $this->spent(ModelSpending::today())),
                    TextEntry::make('month')
                        ->label(__('admin.settings.spending.month'))
                        ->state(fn (): string => $this->spent(ModelSpending::lastDays(30))),
                    TextInput::make('daily_limit')
                        ->label(__('admin.settings.spending.limit'))
                        ->helperText(__('admin.settings.spending.limit_hint'))
                        ->prefix('$')
                        ->numeric()
                        ->step(0.01)
                        ->required()
                        ->minValue(0)
                        ->maxValue(100)
                        ->columnSpanFull(),
                ]),
            Section::make(__('admin.settings.mail.title'))
                ->description(__('admin.settings.mail.about'))
                ->schema([
                    TextInput::make('technical_email')
                        ->label(__('admin.settings.mail.email'))
                        ->helperText(__('admin.settings.mail.email_hint'))
                        ->email()
                        ->trim()
                        ->maxLength(255),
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
                        Action::make('save')->label(__('admin.settings.save'))->submit('form'),
                    ]),
                ]),
        ]);
    }

    public function getTitle(): string
    {
        return __('admin.settings.title');
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.settings.title');
    }

    private function fillForm(): void
    {
        $this->form->fill([
            'daily_limit' => number_format(app(DailyLimit::class)->usd(), 2, '.', ''),
            'technical_email' => Settings::current()->technical_email,
        ]);
    }

    /**
     * @param  Closure(): ?string  $secret
     */
    private function secretEntry(string $name, Closure $secret, string $openPart, string $none): TextEntry
    {
        return TextEntry::make($name)
            // Not a placeholder: with it Filament does not show the button
            ->state(fn (): string => $this->masked($secret(), $openPart) ?? __("admin.settings.{$none}"))
            ->color(fn (): ?string => blank($secret()) ? 'gray' : null)
            // Otherwise the button goes to the far edge of the page, away from the key
            ->extraEntryWrapperAttributes(['style' => 'width: fit-content'])
            ->extraAttributes(['style' => 'align-items: center']);
    }

    private function editBot(): Action
    {
        return $this->editSecret('editBot', 'bot.token', isSet: fn (BotAccount $bot): bool => filled($bot->token()))
            ->schema([
                $this->secretInput('bot_token')
                    ->label(__('admin.settings.bot.new_token'))
                    ->helperText(__('admin.settings.bot.token_hint'))
                    // It becomes a part of an address, so nothing else may get in
                    ->regex('/^\d+:[A-Za-z0-9_-]+$/')
                    ->validationMessages(['regex' => __('admin.settings.bot.token_wrong')]),
            ])
            ->action(function (array $data, array $arguments, Action $action, BotAccount $bot): void {
                $username = $this->checkToken($bot, $data['bot_token']);
                if ($arguments['check'] ?? false) {
                    $this->notify('bot.token_right', values: ['name' => $username]);
                    $action->halt();
                }

                $this->switchBot($bot, $data['bot_token'], $username);
                $this->notify('saved', body: $bot->hasPublicAddress() ? 'bot.press_start' : 'bot.connect_tunnel');
            })
            ->extraModalFooterActions(fn (Action $action, BotAccount $bot): array => [
                $this->checkButton($action),
                $this->deleteButton('bot', filled($bot->token()))->action(function (BotAccount $bot): void {
                    $bot->disconnect();
                    $this->notify('deleted');
                }),
            ]);
    }

    private function editKey(): Action
    {
        return $this->editSecret('editKey', 'model.key', isSet: fn (OpenAiKey $openAi): bool => filled($openAi->current()))
            ->schema([
                $this->secretInput('openai_key')->label(__('admin.settings.model.new_key')),
            ])
            ->action(function (array $data, array $arguments, Action $action, OpenAiKey $openAi): void {
                $this->checkKey($openAi, $data['openai_key']);
                if ($arguments['check'] ?? false) {
                    $this->notify('model.key_right');
                    $action->halt();
                }

                Settings::current()->fill(['openai_key' => $data['openai_key']])->save();
                $this->notify('saved');
            })
            ->extraModalFooterActions(fn (Action $action, OpenAiKey $openAi): array => [
                $this->checkButton($action),
                $this->deleteButton('model', filled($openAi->current()))->action(function (): void {
                    Settings::current()->fill(['openai_key' => null])->save();
                    $this->notify('deleted');
                }),
            ]);
    }

    /**
     * The button next to a key. It opens a window where the key is replaced or deleted.
     */
    private function editSecret(string $name, string $heading, Closure $isSet): Action
    {
        return Action::make($name)
            ->label(fn (Action $action): string => __($action->evaluate($isSet) ? 'admin.settings.edit' : 'admin.settings.add'))
            ->button()
            ->outlined()
            ->size(Size::Small)
            ->color('gray')
            ->modalHeading(__("admin.settings.{$heading}"))
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel(__('admin.settings.save'));
    }

    /**
     * Sends the same window as "save" does, only marked: the key is checked, and the window stays open.
     */
    private function checkButton(Action $window): Action
    {
        return $window->makeModalSubmitAction('check', ['check' => true])->label(__('admin.settings.check'));
    }

    private function deleteButton(string $section, bool $isSet): Action
    {
        return Action::make('delete')
            ->label(__('admin.settings.delete'))
            ->color('danger')
            ->outlined()
            ->visible($isSet)
            ->requiresConfirmation()
            ->modalHeading(__("admin.settings.{$section}.delete"))
            ->modalDescription(__("admin.settings.{$section}.delete_hint"))
            ->modalSubmitActionLabel(__('admin.settings.delete'))
            // Closes the window of the key too
            ->cancelParentActions();
    }

    private function secretInput(string $name): TextInput
    {
        return TextInput::make($name)
            ->required()
            ->password()
            ->revealable()
            // Otherwise the browser offers a saved password here
            ->autocomplete('new-password')
            ->trim()
            ->maxLength(500);
    }

    private function checkToken(BotAccount $bot, string $token): string
    {
        try {
            return $bot->findUsername($token) ?? $this->fail('bot_token', 'bot.token_wrong');
        } catch (HttpClientException) {
            $this->fail('bot_token', 'bot.not_checked');
        }
    }

    private function checkKey(OpenAiKey $openAi, string $key): void
    {
        try {
            $openAi->isAccepted($key) || $this->fail('openai_key', 'model.key_wrong');
        } catch (HttpClientException) {
            $this->fail('openai_key', 'model.not_checked');
        }
    }

    private function switchBot(BotAccount $bot, string $token, string $username): void
    {
        try {
            $bot->switchTo($token, $username);
        } catch (HttpClientException) {
            $this->fail('bot_token', 'bot.not_connected');
        }
    }

    /**
     * @param  array<string, string>  $values  for the title
     */
    private function notify(string $title, string $status = 'success', ?string $body = null, array $values = []): void
    {
        Notification::make()
            ->status($status)
            ->title(__("admin.settings.{$title}", $values))
            ->body($body === null ? null : (string) __("admin.settings.{$body}"))
            ->send();
    }

    /**
     * "sk-proj-••••1234": the beginning is no secret, and the end tells which key it is.
     * The rest must not get to the browser.
     */
    private function masked(#[SensitiveParameter] ?string $secret, string $openPart): ?string
    {
        if (blank($secret)) {
            return null;
        }

        preg_match($openPart, $secret, $beginning);

        return ($beginning[0] ?? '').'••••'.substr($secret, -4);
    }

    /**
     * "$0.0043 · 14 запитів · без відповіді: 2"
     */
    private function spent(ModelSpending $spending): string
    {
        return implode(' · ', array_filter([
            // A day costs less than a cent, two digits would show nothing
            '$'.number_format($spending->usd, $spending->usd < 1 ? 4 : 2),
            trans_choice('admin.settings.spending.calls', $spending->calls),
            $spending->failedCalls > 0 ? (string) __('admin.settings.spending.failed', ['count' => $spending->failedCalls]) : null,
        ]));
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages(["mountedActions.0.data.{$field}" => __("admin.settings.{$message}")]);
    }
}
