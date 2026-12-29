<?php

namespace App\Telegram\Handlers;

use App\Enums\FeedbackReason;
use App\Exceptions\OutdatedButton;
use App\Models\Decision;
use App\Models\Feedback;
use App\Models\SearchCriterion;
use App\Models\User;
use App\Telegram\CurrentUser;
use App\Telegram\PressedMessage;
use Illuminate\Support\Facades\Cache;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\Message\ReplyParameters;

/**
 * The button "the bot is wrong" under a card: what is wrong, which wish, and a word from the person
 * if they like. No model is asked here.
 */
class FeedbackHandler
{
    private const MAX_COMMENT = 500;

    /** How long the next message is taken for a comment, not for a talk about the search */
    private const COMMENT_MINUTES = 10;

    public function __invoke(Nutgram $bot, string $id): void
    {
        $decision = $this->pressed($bot, $id);

        $bot->sendMessage(
            __('feedback.ask'),
            reply_markup: $this->reasons($decision),
            // Under which card it is
            reply_parameters: $decision->telegram_message_id !== null
                ? new ReplyParameters(message_id: $decision->telegram_message_id, allow_sending_without_reply: true)
                : null,
        );
    }

    public function reason(Nutgram $bot, string $id, string $reason): void
    {
        $decision = $this->pressed($bot, $id);
        $reason = FeedbackReason::tryFrom($reason) ?? throw new OutdatedButton(__('feedback.gone'));

        if ($reason === FeedbackReason::Wish) {
            PressedMessage::edit($bot, __('feedback.which_wish'), $this->rows([
                ...$decision->search->wishes->map(
                    fn (SearchCriterion $wish) => $this->button($wish->wish, 'wish', $decision, (string) $wish->criterion_id),
                )->all(),
                $this->button(__('feedback.not_in_search'), 'wish', $decision, '0'),
                $this->button(__('feedback.back'), 'back', $decision),
                $this->cancelButton(),
            ]));

            return;
        }

        $this->keep($bot, Feedback::give($decision, $reason));
    }

    public function wish(Nutgram $bot, string $id, string $criterionId): void
    {
        $decision = $this->pressed($bot, $id);
        $wish = $decision->search->wishes->firstWhere('criterion_id', (int) $criterionId);

        // Not a mistake: the bot was not told about it
        if ($wish === null) {
            PressedMessage::edit($bot, __('feedback.add_to_search'));

            return;
        }

        $this->keep($bot, Feedback::give($decision, FeedbackReason::Wish, $wish->criterion_id));
    }

    /**
     * From the wishes to the reasons.
     */
    public function back(Nutgram $bot, string $id): void
    {
        PressedMessage::edit($bot, __('feedback.ask'), $this->reasons($this->pressed($bot, $id)));
    }

    /**
     * Nothing is written until a reason is chosen, so there is nothing to delete.
     */
    public function cancel(Nutgram $bot): void
    {
        $bot->answerCallbackQuery();
        PressedMessage::edit($bot, __('feedback.canceled'));
    }

    public function done(Nutgram $bot): void
    {
        $bot->answerCallbackQuery();
        Cache::forget($this->key(CurrentUser::of($bot)));
        PressedMessage::edit($bot, __('feedback.thanks'));
    }

    /**
     * @return bool whether the message was a comment to a complaint
     */
    public function takeComment(Nutgram $bot): bool
    {
        $key = $this->key(CurrentUser::of($bot));
        $feedback = Feedback::whereKey(Cache::get($key))->first();
        $comment = trim((string) $bot->message()?->text);
        if ($feedback === null || $comment === '') {
            return false;
        }

        if (mb_strlen($comment) > self::MAX_COMMENT) {
            $bot->sendMessage(__('feedback.too_long', ['max' => self::MAX_COMMENT]));

            return true;
        }

        Cache::forget($key);
        $feedback->update(['comment' => $comment]);
        $bot->sendMessage(__('feedback.thanks'));

        return true;
    }

    private function keep(Nutgram $bot, Feedback $feedback): void
    {
        Cache::put($this->key($feedback->user), $feedback->id, now()->addMinutes(self::COMMENT_MINUTES));

        PressedMessage::edit($bot, __('feedback.kept', ['max' => self::MAX_COMMENT]), $this->rows([
            new InlineKeyboardButton(__('feedback.done'), callback_data: 'feedback:done'),
        ]));
    }

    /**
     * The number comes from Telegram and may be made up: a card is only for its owner.
     *
     * @throws OutdatedButton
     */
    private function pressed(Nutgram $bot, string $id): Decision
    {
        $decision = Decision::whereRelation('search', 'user_id', CurrentUser::of($bot)->id)->find($id)
            ?? throw new OutdatedButton(__('feedback.gone'));

        // Until this the button shows that it is loading
        $bot->answerCallbackQuery();

        return $decision;
    }

    public function stopWaiting(User $user): void
    {
        Cache::forget($this->key($user));
    }

    private function key(User $user): string
    {
        return "feedback-comment:{$user->id}";
    }

    private function reasons(Decision $decision): InlineKeyboardMarkup
    {
        return $this->rows([
            ...array_map(
                fn (FeedbackReason $reason) => $this->button(__("feedback.reasons.{$reason->value}"), 'reason', $decision, $reason->value),
                FeedbackReason::cases(),
            ),
            $this->cancelButton(),
        ]);
    }

    private function cancelButton(): InlineKeyboardButton
    {
        return new InlineKeyboardButton(__('feedback.cancel'), callback_data: 'feedback:cancel');
    }

    /**
     * @param  string  ...$value  what the route takes after the id
     */
    private function button(string $text, string $action, Decision $decision, string ...$value): InlineKeyboardButton
    {
        return new InlineKeyboardButton($text, callback_data: implode(':', ['feedback', $action, $decision->id, ...$value]));
    }

    /**
     * @param  array<InlineKeyboardButton>  $buttons  one in a row: the words are long
     */
    private function rows(array $buttons): InlineKeyboardMarkup
    {
        return array_reduce($buttons, fn (InlineKeyboardMarkup $markup, InlineKeyboardButton $button) => $markup->addRow($button), new InlineKeyboardMarkup);
    }
}
