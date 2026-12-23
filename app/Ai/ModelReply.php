<?php

namespace App\Ai;

final readonly class ModelReply
{
    /**
     * @param  array<string, mixed>  $data  has the shape of the agent's schema, but nobody has checked that it is true
     */
    public function __construct(
        public array $data,
        public ModelUsage $usage,
    ) {}
}
