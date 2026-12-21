<?php

// Only the rules our forms use, the rest falls back to English.
// Messages do not name the field: they are shown right under it
return [
    'after_or_equal' => 'Дата вже минула.',
    'digits' => 'Потрібно цифр: :digits.',
    'date' => 'Введіть дату.',
    'email' => 'Введіть адресу на зразок name@example.com.',
    'integer' => 'Введіть ціле число.',
    'max' => [
        'numeric' => 'Не більше ніж :max.',
        'string' => 'Максимум символів: :max.',
    ],
    'min' => [
        'numeric' => 'Не менше ніж :min.',
    ],
    'numeric' => 'Лише цифри.',
    'required' => 'Заповніть це поле.',
    'unique' => 'Таке значення вже є.',
];
