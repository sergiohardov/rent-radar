<?php

return [
    'price_unknown' => 'Ціна не вказана',
    'euro_two_room' => 'Євродвушка',
    'rooms' => ':count кімната|:count кімнати|:count кімнат',
    'floor' => ':floor поверх',
    'floor_of' => ':floor поверх з :total',
    // The keys are the values of App\Matching\Condition
    'unknown' => [
        'price' => 'Ціна: не вдалося порівняти з бюджетом',
        'rooms' => 'Кімнати: не вказано',
        'floor' => 'Поверх: не вказано',
        'not last floor' => 'Чи останній поверх: не вказано',
        'area' => 'Площа: не вказано',
    ],
    'term' => 'Зверніть увагу на строк: «:quote»',
    'open' => 'Відкрити на :site',
    'more_photos' => 'Більше фото',
    'photos_gone' => 'Цих фото вже немає',
    'photos_failed' => 'Не вдалося завантажити фото. Їх видно в оголошенні на :site.',
    // An invented flat for people without an invite
    'sample' => [
        'intro' => 'Ось приклад картки. Квартира вигадана:',
        'address' => 'вул. Генуезька · Аркадія',
        'description' => 'Здається до 15 травня',
    ],
];
