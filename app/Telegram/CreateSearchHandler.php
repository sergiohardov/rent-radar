<?php

namespace App\Telegram;

use App\Models\SearchDraft;
use App\Models\User;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * The button "create a search" of the menu: the bot asks to describe the flat in one
 * message and keeps it as a draft.
 */
class CreateSearchHandler
{
    public function __construct(
        private readonly MySearchHandler $mySearch,
    ) {}

    public function __invoke(Nutgram $bot): void
    {
        $user = $this->person($bot);

        // An old menu may still offer to create one more
        if ($user->search()->exists()) {
            ($this->mySearch)($bot);

            return;
        }

        $draft = $user->searchDraft()->firstOrCreate();

        $bot->sendMessage($this->text($draft), parse_mode: ParseMode::HTML, reply_markup: $this->buttons($draft));
    }

    /**
     * The message that came after the bot had asked for a description.
     */
    public function describe(Nutgram $bot, SearchDraft $draft): void
    {
        $text = trim((string) $bot->message()?->text);
        $problem = $this->problem($text);

        // The draft still waits, so the next message is a new try
        if ($problem !== null) {
            $bot->sendMessage(
                __("draft.{$problem}", ['length' => mb_strlen($text), 'max' => SearchDraft::MAX_LENGTH]),
                reply_markup: $this->buttons($draft),
            );

            return;
        }

        $draft->update(['text' => $text]);

        $bot->sendMessage($this->text($draft), parse_mode: ParseMode::HTML, reply_markup: $this->buttons($draft));
    }

    public function rewrite(Nutgram $bot, string $id): void
    {
        $draft = $this->pressed($bot, $id);
        if ($draft === null) {
            return;
        }

        $draft->update(['text' => null]);
        PressedMessage::edit($bot, $this->text($draft), $this->buttons($draft));
    }

    public function cancel(Nutgram $bot, string $id): void
    {
        $draft = $this->pressed($bot, $id);
        if ($draft === null) {
            return;
        }

        $draft->delete();
        PressedMessage::edit($bot, __('draft.canceled'));
    }

    /**
     * Why the message is not a description: a key in lang/uk/draft.php. A photo has no text at all.
     */
    private function problem(string $text): ?string
    {
        $length = mb_strlen($text);

        return match (true) {
            $length === 0 => 'only_text',
            $length < SearchDraft::MIN_LENGTH => 'too_short',
            $length > SearchDraft::MAX_LENGTH => 'too_long',
            default => null,
        };
    }

    /**
     * The id comes from Telegram and may be made up, so the draft is looked for only
     * among those of this person.
     */
    private function pressed(Nutgram $bot, string $id): ?SearchDraft
    {
        $draft = $this->person($bot)->searchDraft()->find($id);

        // Until this the button shows that it is loading
        $draft === null
            ? $bot->answerCallbackQuery(text: __('draft.gone'))
            : $bot->answerCallbackQuery();

        return $draft;
    }

    /** OnlyPeopleInside has already checked that they are here */
    private function person(Nutgram $bot): User
    {
        return User::where('telegram_id', $bot->userId())->firstOrFail();
    }

    private function text(SearchDraft $draft): string
    {
        return $draft->isWaiting()
            ? __('draft.ask', ['max' => SearchDraft::MAX_LENGTH])
            : __('draft.saved', ['text' => e($draft->text)]);
    }

    private function buttons(SearchDraft $draft): InlineKeyboardMarkup
    {
        $actions = $draft->isWaiting() ? ['cancel'] : ['rewrite', 'cancel'];

        return (new InlineKeyboardMarkup)->addRow(...array_map(
            fn (string $action) => new InlineKeyboardButton(
                __("draft.buttons.{$action}"),
                callback_data: "draft:{$action}:{$draft->id}",
            ),
            $actions,
        ));
    }
}
