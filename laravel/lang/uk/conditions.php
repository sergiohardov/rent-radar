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
];
