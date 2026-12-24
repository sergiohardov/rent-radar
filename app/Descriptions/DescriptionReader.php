<?php

namespace App\Descriptions;

use App\Ai\ModelFailed;
use App\Models\User;

/**
 * A language model that turns the words of a person into the conditions of a search.
 */
interface DescriptionReader
{
    /**
     * @param  User|null  $user  who wrote it, the call counts towards their limit
     * @param  string|null  $model  a key of "models" in config/ai.php, null for the default one
     *
     * @throws ModelFailed
     */
    public function read(string $text, ?User $user = null, ?string $model = null): Description;
}
