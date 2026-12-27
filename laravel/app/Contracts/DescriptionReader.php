<?php

namespace App\Contracts;

use App\Exceptions\ModelFailed;
use App\Models\User;
use App\Services\Descriptions\Description;

/**
 * A language model that turns the words of a person into the conditions of a search.
 */
interface DescriptionReader
{
    /**
     * @param  User|null  $user  who wrote it, the call counts towards their limit
     * @param  string|null  $model  a key of "models" in config/ai.php, null for the default one
     * @param  Description|null  $current  the conditions the last line of the text corrects: what it does
     *                                     not touch stays as it is there. Null for a new description
     *
     * @throws ModelFailed
     */
    public function read(string $text, ?User $user = null, ?string $model = null, ?Description $current = null): Description;
}
