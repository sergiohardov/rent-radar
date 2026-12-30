<?php

namespace App\Telegram\Handlers;

use App\Enums\DraftOutcome;
use App\Enums\DraftStep;
use App\Enums\PlaceKind;
use App\Exceptions\OutdatedButton;
use App\Models\City;
use App\Models\SearchDraft;
use App\Services\Descriptions\ConfirmDraft;
use App\Services\Descriptions\MentionedPlace;
use App\Services\Descriptions\ReadDraft;
use App\Services\Descriptions\ReadingLimits;
use App\Services\Descriptions\SettlePlaces;
use App\Services\Places\Shape;
use App\Telegram\CurrentUser;
use App\Telegram\DraftMessage;
use App\Telegram\Menu;
use App\Telegram\PressedMessage;
use App\Telegram\SearchSummary;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Properties\ChatAction;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use SergiX44\Nutgram\Telegram\Types\Message\Message;

/**
 * The talk in which a person creates a search or changes the one they have. They describe it
 * in a message, the bot shows how it understood, and they confirm that or correct it by one
 * more message. All the talk is kept in the draft, so here is only what to do at each step.
 */
class DraftHandler
{
    /** A point so far from a street of the city is in another place */
    private const FAR_METRES = 50000;

    public function __construct(
        private readonly FeedbackHandler $feedback,
        private readonly MySearchHandler $mySearch,
        private readonly ReadDraft $reader,
        private readonly ConfirmDraft $confirmation,
        private readonly DraftMessage $message,
        private readonly SearchSummary $summary,
        private readonly SettlePlaces $places,
    ) {}

    /**
     * The button "create a search" of the menu.
     */
    public function create(Nutgram $bot): void
    {
        $user = CurrentUser::of($bot);

        // An old menu may still offer to create one more
        if ($user->search()->exists()) {
            ($this->mySearch)($bot);

            return;
        }

        $this->feedback->stopWaiting($user);
        $draft = $user->searchDraft()->firstOrCreate();
        $this->replace($bot, $draft, $this->message->text($draft));
    }

    /**
     * The button "change" under "my search". The search works as before until the change is confirmed.
     */
    public function change(Nutgram $bot, string $id): void
    {
        $search = $this->mySearch->pressed($bot, $id);

        $this->feedback->stopWaiting(CurrentUser::of($bot));
        // A search from the seeder has no text, its conditions say the same
        $search->update(['text' => $search->text ?? $this->summary->plain($search)]);

        $draft = CurrentUser::of($bot)->searchDraft()->updateOrCreate([], ['search_id' => $search->id]);
        $draft->startOver();
        $this->moveTo($bot, $draft, $bot->messageId());
        $this->show($bot, $draft);
    }

    /**
     * Any message while there is a draft: the description, the city or a correction.
     */
    public function answer(Nutgram $bot, SearchDraft $draft): void
    {
        $point = $bot->message()?->location;
        if ($point !== null) {
            $this->takePoint($bot, $draft, Shape::point($point->latitude, $point->longitude));

            return;
        }

        $message = trim((string) $bot->message()?->text);
        $length = mb_strlen($message);

        $problem = match (true) {
            // A photo has no text at all
            $length === 0 => 'only_text',
            // A correction may be as short as "до 17"
            $length < SearchDraft::MIN_LENGTH && $draft->step()->isFirst() => 'too_short',
            $length > SearchDraft::MAX_LENGTH => 'too_long',
            default => null,
        };

        // The draft stays as it was, so the next message is a new try
        $problem === null
            ? $this->read($bot, $draft, $message)
            : $this->send($bot, $draft, __("draft.{$problem}", ['length' => $length, 'max' => SearchDraft::MAX_LENGTH]));
    }

    /**
     * A point from the map of Telegram, without the model: the bot looks around it. It takes the
     * place the bot asks about, or goes to the rest of them.
     */
    private function takePoint(Nutgram $bot, SearchDraft $draft, Shape $shape): void
    {
        $description = $draft->current();
        if ($description === null || ! ($draft->canBeEdited() || $draft->step() === DraftStep::Place)) {
            $this->send($bot, $draft, __('draft.place.point_early'));

            return;
        }

        // A pin in another city. Any street will do: a city is smaller than this
        $street = ($draft->city ?? $draft->search?->city)?->places()->where('kind', PlaceKind::Street)->whereNotNull('shape')->first();
        if ($street?->shape !== null && $shape->distanceTo($street->shape) > self::FAR_METRES) {
            $this->send($bot, $draft, __('draft.place.far'));

            return;
        }
        $asked = $draft->unclearPlace();
        // There is one point: a new one is in place of the old
        $rest = array_filter($description->places, fn (MentionedPlace $place) => $place !== $asked && $place->kind !== PlaceKind::Point);
        $point = MentionedPlace::point(__('draft.place.point'), $shape, MentionedPlace::NEAR_METRES);
        $before = $draft->asSearch();

        $draft->update([
            'text' => $draft->textWith(__('draft.place.point')),
            'description' => $description->withPlaces([...array_values($rest), $point]),
        ]);
        $this->replace($bot, $draft, $this->message->text($draft, $before));
    }

    public function retry(Nutgram $bot, string $id): void
    {
        $draft = $this->pressed($bot, $id);

        // Under an old message: the text has been read since then or is being written again
        $draft->step() === DraftStep::Retry
            ? $this->read($bot, $draft, (string) $draft->text)
            : $this->show($bot, $draft);
    }

    public function chooseCity(Nutgram $bot, string $id, string $cityId): void
    {
        $draft = $this->pressed($bot, $id);
        $city = City::searchable()->find($cityId);

        if ($city !== null && $draft->description !== null && $draft->step() === DraftStep::City) {
            $draft->update([
                'text' => $draft->textWith($city->name),
                'city_id' => $city->id,
                'description' => $this->places->settle($draft->description->inCity($city)->withPlaces($draft->description->places), $city),
            ]);
        }

        $this->show($bot, $draft);
    }

    public function choosePlace(Nutgram $bot, string $id, string $placeId): void
    {
        $draft = $this->pressed($bot, $id);

        // Under an old message: the bot asks about another place now
        if (isset($draft->unclearPlace()->options[$placeId])) {
            $this->settlePlace($draft, (int) $placeId);
        }

        $this->show($bot, $draft);
    }

    public function skipPlace(Nutgram $bot, string $id, string $version): void
    {
        $draft = $this->pressed($bot, $id);

        if ($draft->version() === $version) {
            $this->settlePlace($draft, null);
        }

        $this->show($bot, $draft);
    }

    public function confirm(Nutgram $bot, string $id, string $version): void
    {
        $draft = $this->pressed($bot, $id);

        // The person has corrected it since this message: show what they would confirm
        if ($draft->version() !== $version) {
            $this->show($bot, $draft);

            return;
        }

        $search = $this->confirmation->confirm($draft);
        if ($search === null) {
            ($this->mySearch)($bot);

            return;
        }

        $this->mySearch->show($bot, $search);
        // An edited message cannot change the menu, and after a new search it still offers to create one
        $bot->sendMessage(
            __($draft->search_id === null ? 'draft.confirmed' : 'draft.change.done')
                .($search->isPaused() ? '' : "\n\n".__($search->city->isCollecting() ? 'search.collecting' : 'search.checking')),
            reply_markup: Menu::keyboard(CurrentUser::of($bot)),
        );
    }

    public function rewrite(Nutgram $bot, string $id): void
    {
        $draft = $this->pressed($bot, $id);

        $draft->startOver();
        $this->show($bot, $draft);
    }

    public function cancel(Nutgram $bot, string $id): void
    {
        $draft = $this->pressed($bot, $id);

        $draft->delete();
        $draft->search === null
            ? PressedMessage::edit($bot, __('draft.canceled'))
            : $this->mySearch->show($bot, $draft->search);
    }

    /**
     * The answer about the place the bot asks for now.
     */
    private function settlePlace(SearchDraft $draft, ?int $placeId): void
    {
        $asked = $draft->unclearPlace();
        if ($asked === null || $draft->description === null) {
            return;
        }

        $draft->update(['description' => $draft->description->withPlaces(array_map(
            // The same name said twice is the same place
            fn (MentionedPlace $place) => ! $place->isSettled && $place->mention === $asked->mention ? $place->settled($placeId) : $place,
            $draft->description->places,
        ))]);
    }

    /**
     * Takes a few seconds, meanwhile the person sees that the bot is typing.
     */
    private function read(Nutgram $bot, SearchDraft $draft, string $message): void
    {
        $bot->sendChatAction(ChatAction::TYPING);

        $before = $draft->asSearch();
        $outcome = $this->reader->read($draft, $message);

        match ($outcome) {
            DraftOutcome::Understood => $this->replace($bot, $draft, $this->message->text($draft, $before)),
            DraftOutcome::NotSearch => $draft->step()->isFirst()
                ? $this->send($bot, $draft, __('draft.not_search'))
                : $this->replace($bot, $draft, __('draft.not_change')."\n\n".$this->message->text($draft)),
            DraftOutcome::OtherHousing => $this->send($bot, $draft, __('draft.other_housing')),
            DraftOutcome::Failed => $this->send($bot, $draft, __($draft->step()->isFirst() ? 'draft.failed' : 'draft.failed_change')),
            DraftOutcome::NoTriesLeft => $this->send($bot, $draft, $this->limitText('draft.limit.person', $draft)),
            DraftOutcome::ClosedToday => $this->send($bot, $draft, $this->limitText('draft.limit.everyone', $draft)),
            DraftOutcome::OffTopic => $this->send($bot, $draft, __('draft.limit.off_topic')),
            // These are not about the draft as it is now, so without its buttons
            DraftOutcome::Busy => $bot->sendMessage(__('draft.busy')),
            DraftOutcome::Gone => $bot->sendMessage(__('draft.late')),
        };
    }

    private function limitText(string $key, SearchDraft $draft): string
    {
        return implode("\n\n", array_filter([
            __($key, ['count' => ReadingLimits::PER_DAY]),
            $draft->canBeEdited() ? __('draft.limit.by_buttons') : null,
            $draft->step()->isFirst() ? __('draft.limit.saved') : null,
        ]));
    }

    /**
     * An answer about the last message only. The one that shows the draft stays: "confirm" is under
     * this one too, and the person must see what they confirm.
     */
    private function send(Nutgram $bot, SearchDraft $draft, string $text): ?Message
    {
        $this->keepCardsWaiting($draft);

        return $bot->sendMessage($text, parse_mode: ParseMode::HTML, reply_markup: $this->message->buttons($draft));
    }

    /**
     * Shows the draft in a new message, under what the person has written, in place of the last one.
     */
    private function replace(Nutgram $bot, SearchDraft $draft, string $text): void
    {
        $this->moveTo($bot, $draft, $this->send($bot, $draft, $text)?->message_id);
    }

    /**
     * The bot shows a draft in one message: the last one goes, what it says is not so any more.
     */
    private function moveTo(Nutgram $bot, SearchDraft $draft, ?int $messageId): void
    {
        $last = $draft->telegram_message_id;
        if ($messageId === null || $messageId === $last) {
            return;
        }

        $draft->update(['telegram_message_id' => $messageId]);
        if ($last === null) {
            return;
        }

        try {
            $bot->deleteMessage((int) $bot->chatId(), $last);
        } catch (TelegramException) {
            // It is older than two days, or the person has deleted it themselves
        }
    }

    /**
     * In place of the message whose button was pressed.
     */
    public function show(Nutgram $bot, SearchDraft $draft): void
    {
        $this->keepCardsWaiting($draft);
        PressedMessage::edit($bot, $this->message->text($draft), $this->message->buttons($draft));
    }

    /**
     * Every answer of the bot starts those few minutes anew, see User::isBusyWithSearch().
     */
    private function keepCardsWaiting(SearchDraft $draft): void
    {
        $draft->touch();
    }

    /**
     * The id comes from Telegram and may be made up, so the draft is looked for only
     * among those of this person.
     *
     * @throws OutdatedButton
     */
    public function pressed(Nutgram $bot, string $id): SearchDraft
    {
        $draft = CurrentUser::of($bot)->searchDraft()->find($id) ?? throw new OutdatedButton(__('draft.gone'));

        // Until this the button shows that it is loading
        $bot->answerCallbackQuery();
        // Whatever the button does, it changes this message
        $this->moveTo($bot, $draft, $bot->messageId());

        return $draft;
    }
}
