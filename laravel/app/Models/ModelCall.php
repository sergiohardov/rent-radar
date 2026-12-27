<?php

namespace App\Models;

use App\Ai\ModelUsage;
use Database\Factories\ModelCallFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * One call to a language model. It is written once and never changed.
 *
 * @property int|null $user_id whose message it was, null when the call is about a listing
 * @property int|null $listing_id
 * @property int $cost in millionths of a dollar
 * @property bool $failed there was no usable answer, though it may still be paid
 */
#[Fillable(['user_id', 'listing_id', 'model', 'input_tokens', 'output_tokens', 'cost', 'duration_ms', 'failed'])]
class ModelCall extends Model
{
    /** @use HasFactory<ModelCallFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    /**
     * @param  int  $startedAt  hrtime(true) before the call
     * @param  list<int>  $forUsers  ids of those the listing was read for, they share the cost
     */
    public static function record(ModelUsage $usage, int $startedAt, bool $failed, ?Listing $listing = null, ?User $user = null, array $forUsers = []): void
    {
        $call = self::create([
            'user_id' => $user?->id,
            // models:compare asks about listings that are not in the database
            'listing_id' => $listing?->id,
            'model' => $usage->model,
            'input_tokens' => $usage->inputTokens,
            'output_tokens' => $usage->outputTokens,
            'cost' => (int) ceil(round($usage->costUsd() * 1_000_000, 3)),
            'duration_ms' => intdiv(hrtime(true) - $startedAt, 1_000_000),
            'failed' => $failed,
        ]);

        $call->share($user !== null ? [$user->id] : $forUsers);
    }

    /**
     * Equally, and the first ones take what is left: together it is the cost to the last millionth.
     *
     * @param  list<int>  $users
     */
    private function share(array $users): void
    {
        $count = count($users);

        $this->users()->attach(array_combine($users, array_map(
            fn (int $place) => ['cost' => intdiv($this->cost, $count) + ($place < $this->cost % $count ? 1 : 0)],
            array_keys($users),
        )));
    }

    /**
     * Whose call it was, with the share of each.
     *
     * @return BelongsToMany<User, $this>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'model_call_shares')->withPivot('cost');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['failed' => 'boolean'];
    }
}
