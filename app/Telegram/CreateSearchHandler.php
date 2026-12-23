<?php

namespace App\Telegram;

use App\Descriptions\ConfirmDraft;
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
 * message, gives it to the model and shows how it was understood. The person confirms
 * it by a button or corrects it by one more message.
 */
class CreateSearchHandler
{
    public function __construct(
        private readonly MySearchHandler $mySearch,
        private readonly ReadDraft $reader,
        private readonly DraftMessage $message,
        private readonly ConfirmDraft $confirmation,
        private readonly SearchSummary $summary,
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
     * A message while there is a draft: the description, the city that was not in it, or a correction.
     */
    public function describe(Nutgram $bot, SearchDraft $draft): void
    {
        $answer = trim((string) $bot->message()?->text);
        $isFirst = $draft->description === null;

        $problem = match (true) {
            // A photo has no text at all
            $answer === '' => 'only_text',
            // A correction may be as short as "до 17"
            $isFirst && mb_strlen($answer) < SearchDraft::MIN_LENGTH => 'too_short',
            mb_strlen($answer) > SearchDraft::MAX_LENGTH => 'too_long',
            default => null,
        };

        // The draft stays as it was, so the next message is a new try
        if ($problem !== null) {
            $this->send($bot, $draft, __("draft.{$problem}", ['length' => mb_strlen($answer), 'max' => SearchDraft::MAX_LENGTH]));

            return;
        }

        // The words before the colon are known to the model, see DescriptionAgent
        $this->read($bot, $draft, match (true) {
            $isFirst => $answer,
            $draft->needsCity() => "{$draft->text}\nМісто: {$answer}",
            default => "{$draft->text}\nВиправлення: {$answer}",
        });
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
        if ($draft->description !== null || $draft->text === null) {
            $this->show($bot, $draft);

            return;
        }

        $this->read($bot, $draft, $draft->text);
    }

    public function chooseCity(Nutgram $bot, string $id, string $cityId): void
    {
        $draft = $this->pressed($bot, $id);
        if ($draft === null) {
            return;
        }

        $city = City::searchable()->find($cityId);
        if ($city !== null && $draft->needsCity()) {
            // Into the text too: a correction later makes the model read it all again
            $draft->update(['text' => "{$draft->text}\nМісто: {$city->name}", 'city_id' => $city->id]);
        }

        $this->show($bot, $draft);
    }

    public function confirm(Nutgram $bot, string $id, string $version): void
    {
        $draft = $this->pressed($bot, $id);
        if ($draft === null) {
            return;
        }

        // The person has corrected it since this message: show what they would confirm
        if ($draft->version() !== $version) {
            $this->show($bot, $draft);

            return;
        }

        $user = $this->person($bot);
        // Another way to have a search already is the seeder
        $search = $user->search()->doesntExist() ? $this->confirmation->confirm($draft) : null;
        if ($search === null) {
            ($this->mySearch)($bot);

            return;
        }

        PressedMessage::edit($bot, $this->summary->text($search));
        // An edited message cannot change the menu, and it still offers to create a search
        $bot->sendMessage(__('draft.confirmed'), reply_markup: Menu::keyboard($user));
    }

    public function rewrite(Nutgram $bot, string $id): void
    {
        $draft = $this->pressed($bot, $id);
        if ($draft === null) {
            return;
        }

        $draft->clear();
        $this->show($bot, $draft);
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
     */
    private function read(Nutgram $bot, SearchDraft $draft, string $text): void
    {
        $bot->sendChatAction(ChatAction::TYPING);

        $outcome = $this->reader->read($draft, $text);

        // The draft is not of this message, so its buttons are not either
        if ($outcome === DraftOutcome::Busy || $outcome === DraftOutcome::Gone) {
            $bot->sendMessage(__($outcome === DraftOutcome::Busy ? 'draft.busy' : 'draft.late'));

            return;
        }

        $isKept = $draft->description !== null;
        $this->send($bot, $draft, match ($outcome) {
            DraftOutcome::Understood => $this->message->text($draft),
            DraftOutcome::NotSearch => $isKept ? $this->message->text($draft) : __('draft.not_search'),
            DraftOutcome::OtherHousing => __('draft.other_housing'),
            DraftOutcome::Failed => $isKept ? __('draft.failed_change') : __('draft.failed'),
        });
    }

    private function show(Nutgram $bot, SearchDraft $draft): void
    {
        PressedMessage::edit($bot, $this->message->text($draft), $this->message->buttons($draft));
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
