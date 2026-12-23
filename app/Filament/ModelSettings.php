<?php

namespace App\Filament;

use App\Models\Settings;
use App\Questions\OpenAiKey;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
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
 * The settings of the language model.
 *
 * @property-read Schema $form
 */
class ModelSettings extends Page
{
    protected static ?string $slug = 'model';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCpuChip;

    // Between the invites and the admins
    protected static ?int $navigationSort = 75;

    /** @var array<string, mixed>|null What is typed in the form. The saved key is never put here: the browser would get it */
    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill();
    }

    public function save(OpenAiKey $openAi): void
    {
        $key = $this->form->getState()['openai_key'];

        try {
            $isAccepted = $openAi->isAccepted($key);
        } catch (HttpClientException) {
            $this->fail(__('admin.model.key_not_checked'));
        }

        if (! $isAccepted) {
            $this->fail(__('admin.model.key_wrong'));
        }

        Settings::current()->fill(['openai_key' => $key])->save();
        $this->form->fill();

        Notification::make()->success()->title(__('admin.model.saved'))->send();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Section::make(__('admin.model.access'))
                ->description(__('admin.model.uses', ['model' => config('ai.model')]))
                ->schema([
                    TextInput::make('openai_key')
                        ->label(__('admin.model.key'))
                        ->helperText(fn (): string => $this->keyHint())
                        ->password()
                        ->revealable()
                        // Otherwise the browser offers a saved password here
                        ->autocomplete('new-password')
                        ->trim()
                        ->required()
                        ->maxLength(500),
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
                        Action::make('save')->label(__('admin.model.save'))->submit('form'),
                    ]),
                ]),
        ]);
    }

    public function getTitle(): string
    {
        return __('admin.model.title');
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.model.title');
    }

    /**
     * The end of the key is enough to tell which one it is.
     */
    private function keyHint(): string
    {
        $key = app(OpenAiKey::class)->current();

        return blank($key) ? __('admin.model.no_key') : __('admin.model.key_now', ['end' => substr($key, -4)]);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['data.openai_key' => $message]);
    }
}
