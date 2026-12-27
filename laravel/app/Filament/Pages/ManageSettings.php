<?php

namespace App\Filament\Pages;

use App\Enums\DailyLimit;
use App\Filament\Actions\EditBot;
use App\Filament\Actions\EditOpenAiKey;
use App\Models\Settings;
use App\Services\Questions\ModelSpending;
use App\Services\Questions\OpenAiKey;
use App\Telegram\BotAccount;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Size;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use SensitiveParameter;

/**
 * The bot, the language model, what it costs and where the technical letters go.
 * The page only shows them: everything is changed in a window behind the button next to it.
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

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(['default' => 1, 'xl' => 2])->schema([
                $this->botCard(),
                $this->modelCard(),
                $this->spendingCard(),
                $this->lettersCard(),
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

    private function botCard(): Section
    {
        $bot = app(BotAccount::class);

        return Section::make(__('admin.settings.bot.title'))
            ->icon(Heroicon::OutlinedPaperAirplane)
            ->afterHeader($this->connection(fn (): bool => filled($bot->token())))
            ->schema([
                TextEntry::make('bot_name')
                    ->label(__('admin.settings.bot.name'))
                    ->state(fn (): ?string => filled($bot->username()) ? "@{$bot->username()}" : null)
                    ->placeholder(__('admin.settings.bot.none'))
                    ->url(fn (): ?string => filled($bot->username()) ? "https://t.me/{$bot->username()}" : null, shouldOpenInNewTab: true)
                    ->color('primary'),
                $this->editable('bot_token', EditBot::make())
                    ->label(__('admin.settings.bot.secret'))
                    ->state(fn (): string => $this->masked($bot->token(), self::BOT_ID)),
            ]);
    }

    private function modelCard(): Section
    {
        $openAi = app(OpenAiKey::class);

        return Section::make(__('admin.settings.model.title'))
            ->icon(Heroicon::OutlinedSparkles)
            ->afterHeader($this->connection(fn (): bool => filled($openAi->current())))
            ->schema([
                TextEntry::make('model_name')
                    ->label(__('admin.settings.model.name'))
                    ->state(config('ai.model')),
                $this->editable('openai_key', EditOpenAiKey::make())
                    ->label(__('admin.settings.model.secret'))
                    ->state(fn (): string => $this->masked($openAi->current(), self::KEY_KIND)),
            ]);
    }

    private function spendingCard(): Section
    {
        return Section::make(__('admin.settings.spending.title'))
            ->icon(Heroicon::OutlinedBanknotes)
            ->columns(['default' => 1, 'sm' => 2])
            ->schema([
                TextEntry::make('today')
                    ->label(__('admin.settings.spending.today'))
                    ->state(fn (): string => $this->spent(ModelSpending::today())),
                TextEntry::make('month')
                    ->label(__('admin.settings.spending.month'))
                    ->state(fn (): string => $this->spent(ModelSpending::lastDays(30))),
                $this->limit('daily_limit', DailyLimit::Listings),
                $this->limit('description_limit', DailyLimit::Descriptions),
            ]);
    }

    private function limit(string $name, DailyLimit $limit): TextEntry
    {
        return $this->editable($name, $this->editLimit($name, $limit))
            ->label(__("admin.settings.spending.{$limit->value}.limit"))
            ->afterLabel($this->status(
                fn (): string => $limit->usd() > 0 ? 'spending.reached' : 'spending.off',
                fn (): string => $limit->usd() > 0 ? 'danger' : 'gray',
            )->visible(fn (): bool => $limit->isReached()))
            ->state(fn (): string => __('admin.settings.spending.limit_state', [
                'limit' => '$'.number_format($limit->usd(), 2),
                'spent' => '$'.number_format(ModelSpending::todayWithin($limit)->usd, 4),
            ]))
            ->columnSpanFull();
    }

    private function lettersCard(): Section
    {
        return Section::make(__('admin.settings.mail.title'))
            ->icon(Heroicon::OutlinedEnvelope)
            ->schema([
                TextEntry::make('letters')
                    ->label(__('admin.settings.mail.kinds'))
                    ->state(__('admin.settings.mail.kinds_list')),
                $this->editable('technical_email', $this->editEmail())
                    ->label(__('admin.settings.mail.email'))
                    ->state(fn (): string => Settings::current()->technical_email ?? __('admin.settings.none')),
            ]);
    }

    private function editLimit(string $name, DailyLimit $limit): Action
    {
        return Action::make("edit_{$name}")
            ->label(__('admin.settings.edit'))
            ->modalHeading(__("admin.settings.spending.{$limit->value}.limit"))
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel(__('admin.settings.save'))
            ->fillForm(fn (): array => [$name => number_format($limit->usd(), 2, '.', '')])
            ->schema([
                TextInput::make($name)
                    ->label(__('admin.settings.spending.limit_input'))
                    ->helperText(__("admin.settings.spending.{$limit->value}.hint"))
                    ->prefix('$')
                    ->numeric()
                    ->step(0.01)
                    ->required()
                    ->minValue(0)
                    ->maxValue(100),
            ])
            ->action(fn (array $data) => $limit->change((float) $data[$name]))
            ->successNotificationTitle(__('admin.settings.saved'));
    }

    private function editEmail(): Action
    {
        return Action::make('editEmail')
            ->label(fn (): string => __(filled(Settings::current()->technical_email) ? 'admin.settings.edit' : 'admin.settings.add'))
            ->modalHeading(__('admin.settings.mail.title'))
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel(__('admin.settings.save'))
            ->fillForm(fn (): array => ['technical_email' => Settings::current()->technical_email])
            ->schema([
                TextInput::make('technical_email')
                    ->label(__('admin.settings.mail.email'))
                    ->helperText(__('admin.settings.mail.email_hint'))
                    ->email()
                    ->trim()
                    ->maxLength(255),
            ])
            ->action(fn (array $data) => Settings::current()->fill($data)->save())
            ->successNotificationTitle(__('admin.settings.saved'));
    }

    /**
     * A value with the button that opens its window.
     */
    private function editable(string $name, Action $edit): TextEntry
    {
        return TextEntry::make($name)
            ->suffixAction($edit->button()->outlined()->size(Size::Small)->color('gray'))
            // Otherwise the button goes to the far edge, away from the value: of the card,
            // or of the label when that is the longer one
            ->extraEntryWrapperAttributes(['style' => 'width: fit-content'])
            ->extraAttributes(['style' => 'align-items: center; width: fit-content']);
    }

    /**
     * @param  Closure(): bool  $isSet
     */
    private function connection(Closure $isSet): Text
    {
        return $this->status(
            fn (): string => $isSet() ? 'connected' : 'not_connected',
            fn (): string => $isSet() ? 'success' : 'warning',
        );
    }

    /**
     * @param  Closure(): string  $text
     * @param  Closure(): string  $color
     */
    private function status(Closure $text, Closure $color): Text
    {
        return Text::make(fn (): string => __("admin.settings.{$text()}"))
            ->badge()
            ->color($color)
            // As high as the title, otherwise the header of the card grows
            ->extraAttributes(['style' => 'line-height: 1rem']);
    }

    /**
     * "sk-proj-••••1234": the beginning is no secret, and the end tells which key it is.
     * The rest must not get to the browser.
     */
    private function masked(#[SensitiveParameter] ?string $secret, string $openPart): string
    {
        if (blank($secret)) {
            // Not an empty state: with it Filament does not show the button
            return __('admin.settings.none');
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
}
