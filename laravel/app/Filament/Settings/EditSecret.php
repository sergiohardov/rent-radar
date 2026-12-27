<?php

namespace App\Filament\Settings;

use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * The button next to a key and its window, where the key is checked, replaced or deleted.
 * The saved key never gets into the window: the browser would have it.
 */
abstract class EditSecret extends Action
{
    /** Where its texts are: admin.settings.{section} */
    abstract protected function section(): string;

    abstract protected function savedSecret(): ?string;

    /**
     * Asks the service whose key it is.
     *
     * @return string|null the name to show, null when the service does not know the key
     *
     * @throws HttpClientException when the service does not answer
     */
    abstract protected function askOwner(#[SensitiveParameter] string $secret): ?string;

    abstract protected function saveSecret(#[SensitiveParameter] string $secret, string $owner): void;

    abstract protected function deleteSecret(): void;

    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->label(fn (): string => __(filled($this->savedSecret()) ? 'admin.settings.edit' : 'admin.settings.add'))
            ->modalHeading(fn (): string => $this->text('secret'))
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel(__('admin.settings.save'))
            ->schema(fn (): array => [$this->secretInput()])
            ->action(function (array $data, array $arguments): void {
                $owner = $this->check($data['secret']);

                if ($arguments['check'] ?? false) {
                    $this->say($this->text('right', ['name' => $owner]));
                    // The window stays open with the key in it, to press "save" next
                    $this->halt();
                }

                $this->saveSecret($data['secret'], $owner);
                $this->say(__('admin.settings.saved'), $this->afterSaving());
            })
            ->extraModalFooterActions(fn (): array => [
                // Sends the same window as "save" does, only marked
                $this->makeModalSubmitAction('check', ['check' => true])->label(__('admin.settings.check')),
                $this->deleteButton(),
            ]);
    }

    protected function secretInput(): TextInput
    {
        return TextInput::make('secret')
            ->label($this->text('new_secret'))
            ->helperText($this->text('hint'))
            ->required()
            ->password()
            ->revealable()
            // Otherwise the browser offers a saved password here
            ->autocomplete('new-password')
            ->trim()
            ->maxLength(500);
    }

    /** What is left to do by hand */
    protected function afterSaving(): ?string
    {
        return null;
    }

    /**
     * @param  array<string, string>  $values
     */
    protected function text(string $key, array $values = []): string
    {
        return __("admin.settings.{$this->section()}.{$key}", $values);
    }

    /** Shows a text of the section under the field, the window stays open */
    protected function fail(string $key): never
    {
        throw ValidationException::withMessages(['mountedActions.0.data.secret' => $this->text($key)]);
    }

    private function check(#[SensitiveParameter] string $secret): string
    {
        try {
            return $this->askOwner($secret) ?? $this->fail('wrong');
        } catch (HttpClientException) {
            $this->fail('not_checked');
        }
    }

    private function deleteButton(): Action
    {
        return Action::make('delete')
            ->label(__('admin.settings.delete'))
            ->color('danger')
            ->outlined()
            ->visible(fn (): bool => filled($this->savedSecret()))
            ->requiresConfirmation()
            ->modalHeading($this->text('delete'))
            ->modalDescription($this->text('delete_hint'))
            ->modalSubmitActionLabel(__('admin.settings.delete'))
            ->action(function (): void {
                $this->deleteSecret();
                $this->say(__('admin.settings.deleted'));
            })
            // Closes the window of the key too
            ->cancelParentActions();
    }

    private function say(string $title, ?string $body = null): void
    {
        Notification::make()->success()->title($title)->body($body)->send();
    }
}
