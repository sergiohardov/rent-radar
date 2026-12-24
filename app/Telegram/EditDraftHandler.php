<?php

namespace App\Telegram;

use App\Descriptions\Description;
use App\Models\Search;
use App\Models\SearchDraft;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Changes the conditions of a draft by buttons. The model is not asked, so this works when
 * it is down or the person has no tries left. All of it happens in one message: the list of
 * conditions, the question about one of them, the list again.
 */
class EditDraftHandler
{
    /** What a button sends => from and to how many rooms */
    private const ROOMS = [
        '1' => [1, 1],
        '2' => [2, 2],
        '3' => [3, 3],
        '4+' => [4, null],
        'any' => [null, null],
    ];

    public function __construct(
        private readonly DraftHandler $drafts,
        private readonly DraftMessage $message,
        private readonly SearchSummary $summary,
    ) {}

    /**
     * The button "change by hand", and "back" under a question.
     */
    public function __invoke(Nutgram $bot, string $id): void
    {
        $draft = $this->pressed($bot, $id);

        if ($draft !== null) {
            $this->showConditions($bot, $draft);
        }
    }

    public function askRooms(Nutgram $bot, string $id): void
    {
        $draft = $this->pressed($bot, $id);
        if ($draft === null) {
            return;
        }

        $button = fn (string $text, string $rooms) => new InlineKeyboardButton($text, callback_data: "draft:rooms:{$draft->id}:{$rooms}");

        PressedMessage::edit(
            $bot,
            '<b>'.$this->summary->rooms($this->search($draft))."</b>\n\n".__('edit.rooms.ask'),
            (new InlineKeyboardMarkup)
                ->addRow($button('1', '1'), $button('2', '2'), $button('3', '3'), $button('4+', '4+'))
                ->addRow($button(__('edit.rooms.any'), 'any'))
                ->addRow(new InlineKeyboardButton(__('edit.back'), callback_data: "draft:edit:{$draft->id}")),
        );
    }

    public function chooseRooms(Nutgram $bot, string $id, string $rooms): void
    {
        $draft = $this->pressed($bot, $id);
        if ($draft === null) {
            return;
        }

        $current = $draft->current();
        $range = self::ROOMS[$rooms] ?? null;

        // The same number again is not a change, there is nothing to confirm
        if ($range !== null && $current !== null && $range !== [$current->roomsMin, $current->roomsMax]) {
            $changed = $current->withRooms(...$range);
            $draft->edit(
                $changed,
                was: $this->summary->rooms($this->search($draft)),
                now: $this->summary->rooms($this->search($draft, $changed)),
            );
        }

        $this->showConditions($bot, $draft);
    }

    private function showConditions(Nutgram $bot, SearchDraft $draft): void
    {
        $isChanged = $draft->description !== null;

        $text = implode("\n\n", [
            '<b>'.__('edit.title').'</b>',
            $this->summary->details($this->search($draft)),
            __('edit.choose').($isChanged ? "\n".__('edit.confirm') : ''),
        ]);

        $cancel = $this->message->button('cancel', $draft);
        $last = $isChanged ? [$this->message->button('confirm', $draft, $draft->version()), $cancel] : [$cancel];

        PressedMessage::edit($bot, $text, (new InlineKeyboardMarkup)
            ->addRow($this->message->button('edit-rooms', $draft))
            ->addRow(...$last));
    }

    /**
     * The search as it would be with these conditions, without them - with those of the draft.
     */
    private function search(SearchDraft $draft, ?Description $description = null): Search
    {
        $description ??= $draft->current();
        assert($description !== null && $draft->city !== null);

        return $description->search($draft->city);
    }

    /**
     * @return SearchDraft|null null when the button is under an old message and the talk is at another
     *                          step, say the bot has asked for the city: it shows that step instead
     *
     * @throws OutdatedButton
     */
    private function pressed(Nutgram $bot, string $id): ?SearchDraft
    {
        $draft = $this->drafts->pressed($bot, $id);

        if (! $draft->canBeEdited()) {
            $this->drafts->show($bot, $draft);

            return null;
        }

        // Cards wait while the person is busy with the search, see User::isBusyWithSearch()
        $draft->touch();

        return $draft;
    }
}
