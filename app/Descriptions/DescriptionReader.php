<?php

namespace App\Descriptions;

use App\Ai\ModelFailed;

/**
 * A language model that turns the words of a person into the conditions of a search.
 */
interface DescriptionReader
{
    /**
     * @param  string|null  $model  a key of "models" in config/ai.php, null for the default one
     *
     * @throws ModelFailed
     */
    public function read(string $text, ?string $model = null): Description;
}
