<?php

// Changing a search by buttons: every condition is a button with its present value

return [
    'ask' => 'Що змінити? Натисніть умову або напишіть словами.',
    'changes' => 'Зміни:',
    'save' => 'Зберегти',
    'close' => 'Закрити',
    'back' => '‹ Назад',
    // On a button, so in short
    'rooms' => [
        'any' => 'Кімнати: усі',
        'exact' => 'Кімнати: :min',
        'min' => 'Кімнати: від :min',
        'max' => 'Кімнати: до :max',
        'between' => 'Кімнати: :min-:max',
        'ask' => 'Скільки кімнат?',
        'no_limit' => 'Будь-яка кількість',
    ],
    'price' => [
        'any' => 'Ціна: будь-яка',
        'max' => 'Ціна: до :price',
        'ask' => <<<'TEXT'
            До якої ціни?

            Іншу суму просто напишіть, наприклад «до :example».
            TEXT,
        'no_limit' => 'Без межі',
    ],
    'floor' => [
        'label' => 'Поверх: :floor',
        'any' => 'будь-який',
        'exact' => ':min',
        'min' => 'від :min',
        'max' => 'до :max',
        'between' => ':min-:max',
        'not_first' => 'не перший',
        'not_last' => 'не останній',
        // They go together, so the screen says what has come of the presses
        'ask' => <<<'TEXT'
            Який поверх?
            Зараз: :now
            TEXT,
        'buttons' => [
            'not_first' => 'Не перший',
            'not_last' => 'Не останній',
        ],
        'no_limit' => 'Будь-який',
    ],
    'area' => [
        'any' => 'Площа: будь-яка',
        'exact' => 'Площа: :min м²',
        'min' => 'Площа: від :min м²',
        'max' => 'Площа: до :max м²',
        'between' => 'Площа: :min-:max м²',
        'ask' => 'Від якої площі?',
        'button' => ':area м²',
        'no_limit' => 'Будь-яка',
    ],
];
