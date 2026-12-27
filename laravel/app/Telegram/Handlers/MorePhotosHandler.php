<?php

namespace App\Telegram\Handlers;

use App\Models\Decision;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Types\Input\InputMediaPhoto;
use SergiX44\Nutgram\Telegram\Types\Message\ReplyParameters;

/**
 * The button under a card: sends the rest of the photos as a reply to it. At
 * once and not through the queue, because the person is waiting.
 */
class MorePhotosHandler
{
    /** As many photos as Telegram takes in one album */
    private const ALBUM_SIZE = 10;

    /** Telegram answers only after it has downloaded the photos */
    private const TIMEOUT_SECONDS = 15;

    public function __invoke(Nutgram $bot, string $decisionId): void
    {
        $decision = Decision::find($decisionId);

        // The number comes from Telegram and may be made up: a card is only for its owner
        if ($decision === null || $decision->search->user->telegram_id !== $bot->userId()) {
            $bot->answerCallbackQuery(text: __('card.photos_gone'));

            return;
        }

        // Until this the button shows that it is loading
        $bot->answerCallbackQuery();

        $card = $decision->telegram_message_id !== null
            ? new ReplyParameters(message_id: $decision->telegram_message_id, allow_sending_without_reply: true)
            : null;

        try {
            $this->send($bot, $this->photos($decision), $card);
        } catch (TelegramException $e) {
            if ($e->getCode() !== 400) {
                throw $e;
            }

            report($e);
            $bot->sendMessage(
                __('card.photos_failed', ['site' => $decision->listing->siteName()]),
                reply_parameters: $card,
            );
        }
    }

    /**
     * The main photo is already in the card.
     *
     * @return list<string>
     */
    private function photos(Decision $decision): array
    {
        return array_slice($decision->listing->photo_urls, 1, self::ALBUM_SIZE);
    }

    /**
     * @param  list<string>  $photos
     */
    private function send(Nutgram $bot, array $photos, ?ReplyParameters $card): void
    {
        $options = ['timeout' => self::TIMEOUT_SECONDS];

        // An album has at least two photos
        if (count($photos) === 1) {
            $bot->sendPhoto($photos[0], reply_parameters: $card, clientOpt: $options);
        } elseif ($photos !== []) {
            $bot->sendMediaGroup(
                array_map(fn (string $url) => new InputMediaPhoto(media: $url), $photos),
                reply_parameters: $card,
                clientOpt: $options,
            );
        }
    }
}
