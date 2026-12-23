<?php

namespace App\Filament;

use App\Models\Settings;
use App\Questions\DailyLimit;
use App\Questions\ModelSpending;
use App\Questions\OpenAiKey;
use App\Telegram\BotAccount;
use BackedEnum;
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
use Filament\Support\Icons\Heroicon;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Validation\ValidationException;

/**
 * The bot, the language model and what it costs. An empty field leaves the saved value as it is.
 *
 * @property-read Schema $form
 */
class ManageSettings extends Page
{
    protected static ?string $slug = 'settings';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    // Below the other sections, the admins included
    protected static ?int $navigationSort = 200;

    /** @var array<string, mixed>|null What is typed in the form. The saved keys are never put here: the browser would get them */
    public ?array $data = [];

    public function mount(): void
    {
        $this->fillForm();
    }

    public function save(BotAccount $bot, OpenAiKey $openAi): void
    {
        ['bot_token' => $token, 'openai_key' => $key, 'daily_limit' => $limit, 'technical_email' => $email] = $this->form->getState();

        // Everything is checked before anything is saved
        $username = filled($token) ? $this->checkToken($bot, $token) : null;
        if (filled($key)) {
            $this->checkKey($openAi, $key);
        }

        if ($username !== null) {
            $this->switchBot($bot, $token, $username);
        }

        $settings = Settings::current()->fill([
            'daily_limit_cents' => (int) round($limit * 100),
            'technical_email' => $email,
            ...(filled($key) ? ['openai_key' => $key] : []),
        ]);
        $isChanged = $settings->isDirty(['daily_limit_cents', 'technical_email', 'openai_key']);
        $settings->save();

        $this->fillForm();
        $this->notify($isChanged, isBotChanged: $username !== null, needsTunnel: ! $bot->hasPublicAddress());
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Section::make(__('admin.settings.bot.title'))
                ->description(fn (): string => $this->botInUse())
                ->schema([
                    $this->secretInput('bot_token')
                        ->label(__('admin.settings.bot.token'))
                        ->helperText(__('admin.settings.bot.token_hint'))
                        // It becomes a part of an address, so nothing else may get in
                        ->regex('/^\d+:[A-Za-z0-9_-]+$/')
                        ->validationMessages(['regex' => __('admin.settings.bot.token_wrong')]),
                ]),
            Section::make(__('admin.settings.model.title'))
                ->description(__('admin.settings.model.uses', ['model' => config('ai.model')]))
                ->schema([
                    $this->secretInput('openai_key')
                        ->label(__('admin.settings.model.key'))
                        ->helperText(fn (): string => $this->keyInUse()),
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

    private function secretInput(string $name): TextInput
    {
        return TextInput::make($name)
            ->placeholder(__('admin.settings.keep'))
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

    private function notify(bool $isChanged, bool $isBotChanged, bool $needsTunnel): void
    {
        $isChanged = $isChanged || $isBotChanged;

        Notification::make()
            ->status($isChanged ? 'success' : 'info')
            ->title(__($isChanged ? 'admin.settings.saved' : 'admin.settings.nothing_to_save'))
            ->body(match (true) {
                ! $isBotChanged => null,
                $needsTunnel => (string) __('admin.settings.bot.connect_tunnel'),
                default => (string) __('admin.settings.bot.press_start'),
            })
            ->send();
    }

    private function botInUse(): string
    {
        $username = app(BotAccount::class)->username();

        return blank($username) ? __('admin.settings.bot.none') : __('admin.settings.bot.now', ['name' => $username]);
    }

    /**
     * The end of the key is enough to tell which one it is.
     */
    private function keyInUse(): string
    {
        $key = app(OpenAiKey::class)->current();

        return blank($key) ? __('admin.settings.model.no_key') : __('admin.settings.model.key_now', ['end' => substr($key, -4)]);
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
        throw ValidationException::withMessages(["data.{$field}" => __("admin.settings.{$message}")]);
    }
}
