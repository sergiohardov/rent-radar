<?php

namespace App\Questions;

enum Answer: string
{
    case Yes = 'yes';
    case No = 'no';
    /** On conditions or in part: "cats, but not dogs" */
    case Conditional = 'conditional';
    /** The listing does not say */
    case Unknown = 'unknown';
}
