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
 * Creates a search and changes it. For the button "create a search" of the menu the bot asks to describe the flat in one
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
     * The button "change" under "my search". The search works as before until the change is confirmed.
     */
    public function change(Nutgram $bot, string $id): void
    {
        $user = $this->person($bot);
        // Only among the searches of this person: the id may be made up
        $search = $user->search()->find($id);
        if ($search === null) {
            $bot->answerCallbackQuery(text: __('search.gone'));

            return;
        }

        $bot->answerCallbackQuery();

        // A search from the seeder has no text, its conditions say the same
        $search->update(['text' => $search->text ?? $this->summary->plain($search)]);

        $draft = $user->searchDraft()->updateOrCreate([], ['search_id' => $search->id]);
        $draft->clear();
        $this->show($bot, $draft);
    }

    /**
     * A message while there is a draft: the description, the city that was not in it, or a correction.
     */
    public function describe(Nutgram $bot, SearchDraft $draft): void
    {
        $answer = trim((string) $bot->message()?->text);

        $problem = match (true) {
            // A photo has no text at all
            $answer === '' => 'only_text',
            // A correction may be as short as "до 17"
            $draft->isBlank() && mb_strlen($answer) < SearchDraft::MIN_LENGTH => 'too_short',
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
            $draft->isBlank() => $answer,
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
        if (! $draft->isBlank() || $draft->text === null) {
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
        $isChange = $draft->search_id !== null;
        // Another way to have a search already is the seeder
        $search = $isChange || $user->search()->doesntExist() ? $this->confirmation->confirm($draft) : null;
        if ($search === null) {
            ($this->mySearch)($bot);

            return;
        }

        $this->mySearch->show($bot, $search);
        // An edited message cannot change the menu, and after a new search it still offers to create one
        $bot->sendMessage(__($isChange ? 'draft.change.done' : 'draft.confirmed'), reply_markup: Menu::keyboard($user));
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
        $draft->search === null
            ? PressedMessage::edit($bot, __('draft.canceled'))
            : $this->mySearch->show($bot, $draft->search);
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

        $isKept = ! $draft->isBlank();
        $this->send($bot, $draft, match ($outcome) {
            DraftOutcome::Understood => $this->message->text($draft),
            DraftOutcome::NotSearch => $isKept ? $this->message->text($draft) : __('draft.not_search'),
            DraftOutcome::OtherHousing => __('draft.other_housing'),
            DraftOutcome::Failed => $isKept ? __('draft.failed_change') : __('draft.failed'),
        });
    }

    private function show(Nutgram $bot, SearchDraft $draft): void
    {
        $this->keepBusy($draft);
        PressedMessage::edit($bot, $this->message->text($draft), $this->message->buttons($draft));
    }

    private function send(Nutgram $bot, SearchDraft $draft, string $text): void
    {
        $this->keepBusy($draft);
        $bot->sendMessage($text, parse_mode: ParseMode::HTML, reply_markup: $this->message->buttons($draft));
    }

    /**
     * Every answer of the bot starts the few minutes anew in which cards wait, see User::isBusyWithSearch().
     */
    private function keepBusy(SearchDraft $draft): void
    {
        $draft->touch();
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
