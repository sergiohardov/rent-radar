<?php

namespace App\Filament\Pages;

use App\Filament\LoginCodes;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use DanHarrin\LivewireRateLimiting\WithRateLimiting;
use Filament\Actions\Action;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\OneTimeCodeInput;
use Filament\Forms\Components\TextInput;
use Filament\Pages\SimplePage;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * Two steps on one page: the email, then the code from the email.
 *
 * @property-read Schema $form
 */
class AuthLogin extends SimplePage
{
    use WithRateLimiting;

    /** @var array<string, mixed>|null What is typed in the form */
    public ?array $data = [];

    /** Where the code was sent. Null means the first step. Locked: the browser cannot change it */
    #[Locked]
    public ?string $email = null;

    public function mount(): void
    {
        if (Filament::auth()->check()) {
            $this->redirect(Filament::getUrl() ?? '/');
        }

        $this->form->fill();
    }

    public function sendCode(LoginCodes $codes): void
    {
        $this->limitByIp('email', 'sendCode', 5);

        $email = $this->form->getState()['email'];

        if ($wait = $codes->send($email)) {
            $this->failWithWait('email', $wait);
        }

        $this->email = $email;
    }

    public function logIn(LoginCodes $codes): ?LoginResponse
    {
        $email = $this->email;

        if ($email === null) {
            return null;
        }

        $this->limitByIp('code', 'logIn', 10);

        $data = $this->form->getState();
        $admin = $codes->check($email, $data['code']);

        if ($admin === null) {
            throw ValidationException::withMessages(['data.code' => __('admin.login.wrong_code')]);
        }

        /** @var StatefulGuard $guard */
        $guard = Filament::auth();
        $guard->login($admin, remember: $data['remember']);
        // A new session id, so an id stolen before the login is useless
        session()->regenerate();

        return app(LoginResponse::class);
    }

    public function back(): void
    {
        $this->email = null;
        $this->resetErrorBag();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            TextInput::make('email')
                ->label(__('admin.login.email'))
                ->email()
                ->required()
                ->maxLength(255)
                ->autofocus()
                ->hidden($this->codeSent(...)),
            OneTimeCodeInput::make('code')
                ->label(__('admin.login.code'))
                ->length(LoginCodes::LENGTH)
                ->required()
                // Spread the boxes to the width of the button, by default they stick to the left
                ->extraAttributes(['style' => 'width: 100%; justify-content: space-between'])
                // The field appears without a page load, so the usual autofocus does not work
                ->extraAlpineAttributes(['x-init' => '$nextTick(() => $el.firstElementChild.focus())'])
                ->belowContent(Action::make('back')
                    ->label(__('admin.login.back'))
                    ->link()
                    ->action('back'))
                ->visible($this->codeSent(...)),
            Checkbox::make('remember')
                ->label(__('admin.login.remember'))
                ->visible($this->codeSent(...)),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        // Closures, because Filament builds this once per request, before the step changes
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler(fn (): string => $this->codeSent() ? 'logIn' : 'sendCode')
                ->footer([
                    Actions::make([
                        Action::make('submit')
                            ->label(fn (): string => $this->codeSent() ? __('admin.login.log_in') : __('admin.login.send_code'))
                            ->submit('form'),
                    ])->fullWidth(),
                ]),
        ]);
    }

    public function getTitle(): string
    {
        return __('admin.login.title');
    }

    public function getHeading(): string
    {
        return __('admin.login.heading');
    }

    public function getSubheading(): ?string
    {
        return $this->email === null ? null : (string) __('admin.login.code_sent', [
            'email' => $this->email,
            'minutes' => LoginCodes::LIFETIME_MINUTES,
        ]);
    }

    /** The second step: the code is asked for, not the email */
    private function codeSent(): bool
    {
        return $this->email !== null;
    }

    private function limitByIp(string $field, string $method, int $perMinute): void
    {
        try {
            $this->rateLimit($perMinute, method: $method);
        } catch (TooManyRequestsException $e) {
            $this->failWithWait($field, $e->secondsUntilAvailable);
        }
    }

    private function failWithWait(string $field, int $seconds): never
    {
        throw ValidationException::withMessages([
            "data.{$field}" => __('admin.login.wait', ['when' => now()->addSeconds($seconds)->diffForHumans()]),
        ]);
    }
}
