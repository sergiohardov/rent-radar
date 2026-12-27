<?php

// Changing the conditions of a search by buttons

return [
    'title' => 'Змінюємо пошук',
    'hint' => 'Натискайте кнопки, умови зміняться тут же.',
    'city_hint' => 'Якщо обрати інше місто, місця з пошуку зникнуть: вони залишаться в попередньому. Нові можна дописати словами.',
    // Only when something is already changed, as the button itself
    'save_hint' => 'Щоб застосувати зміни, натисніть «Зберегти».',
    'save' => 'Зберегти',
    'tabs' => [
        'rooms' => 'Кімнати й ціна',
        'floor' => 'Поверх і площа',
        'city' => 'Місто',
    ],
    'rooms' => [
        'any' => 'усі',
    ],
    'price' => [
        // When there is no limit yet, there is nothing to add to
        'to' => 'до :price',
        'any' => 'Ціна без межі',
    ],
    'floor' => [
        'not_first' => 'Не перший',
        'not_last' => 'Не останній',
        'step' => ':step пов.',
        'to' => 'до :floor пов.',
        'any' => 'Будь-який поверх',
    ],
    'area' => [
        'step' => ':step м²',
        'from' => 'від :area м²',
        'any' => 'Будь-яка площа',
    ],
];
