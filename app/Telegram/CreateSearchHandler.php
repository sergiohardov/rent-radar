<?php

namespace App\Telegram;

use App\Descriptions\DraftOutcome;
use App\Descriptions\ReadDraft;
use App\Models\City;
use App\Models\SearchDraft;
use App\Models\User;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatAction;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;

/**
 * The button "create a search" of the menu: the bot asks to describe the flat in one
 * message, gives it to the model and shows how it was understood.
 */
class CreateSearchHandler
{
    public function __construct(
        private readonly MySearchHandler $mySearch,
        private readonly ReadDraft $reader,
        private readonly DraftMessage $message,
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

        $this->send($bot, $draft, $this->message->text($draft));
    }

    /**
     * A message while the bot waits for one: the description, or the city that was not in it.
     */
    public function describe(Nutgram $bot, SearchDraft $draft): void
    {
        $answer = trim((string) $bot->message()?->text);
        $text = $draft->needsCity() ? "{$draft->text}\nМісто: {$answer}" : $answer;

        $problem = match (true) {
            // A photo has no text at all
            $answer === '' => 'only_text',
            mb_strlen($text) < SearchDraft::MIN_LENGTH => 'too_short',
            mb_strlen($text) > SearchDraft::MAX_LENGTH => 'too_long',
            default => null,
        };

        // The draft still waits, so the next message is a new try
        if ($problem !== null) {
            $this->send($bot, $draft, __("draft.{$problem}", ['length' => mb_strlen($text), 'max' => SearchDraft::MAX_LENGTH]));

            return;
        }

        $this->send($bot, $draft, $this->read($bot, $draft, $text));
    }

    /**
     * The model has failed, the text is in the draft.
     */
    public function retry(Nutgram $bot, string $id): void
    {
        $draft = $this->pressed($bot, $id);
        if ($draft === null) {
            return;
        }

        // An old button: the text has been read since then or is being written again
        $text = $draft->description === null && $draft->text !== null
            ? $this->read($bot, $draft, $draft->text)
            : $this->message->text($draft);

        PressedMessage::edit($bot, $text, $this->message->buttons($draft));
    }

    public function chooseCity(Nutgram $bot, string $id, string $cityId): void
    {
        $draft = $this->pressed($bot, $id);
        if ($draft === null) {
            return;
        }

        $city = City::searchable()->find($cityId);
        if ($city !== null && $draft->needsCity()) {
            $draft->update(['city_id' => $city->id]);
        }

        PressedMessage::edit($bot, $this->message->text($draft), $this->message->buttons($draft));
    }

    public function rewrite(Nutgram $bot, string $id): void
    {
        $draft = $this->pressed($bot, $id);
        if ($draft === null) {
            return;
        }

        $draft->clear();
        PressedMessage::edit($bot, $this->message->text($draft), $this->message->buttons($draft));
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
     * Takes a few seconds, meanwhile the person sees that the bot is typing.
     *
     * @return string what to answer
     */
    private function read(Nutgram $bot, SearchDraft $draft, string $text): string
    {
        $bot->sendChatAction(ChatAction::TYPING);

        return match ($this->reader->read($draft, $text)) {
            DraftOutcome::Understood => $this->message->text($draft),
            DraftOutcome::NotSearch => __('draft.not_search'),
            DraftOutcome::OtherHousing => __('draft.other_housing'),
            DraftOutcome::Failed => __('draft.failed'),
            DraftOutcome::Busy => __('draft.busy'),
        };
    }

    private function send(Nutgram $bot, SearchDraft $draft, string $text): void
    {
        $bot->sendMessage($text, parse_mode: ParseMode::HTML, reply_markup: $this->message->buttons($draft));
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
}
