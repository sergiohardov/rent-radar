<?php

return [
    'old' => '🕓 Оголошення опубліковано понад 30 днів тому. Уточніть, чи квартира ще вільна.',
    'price_unknown' => 'Ціна не вказана',
    'euro_two_room' => 'Євродвушка',
    'rooms' => ':count кімната|:count кімнати|:count кімнат',
    'floor' => ':floor поверх',
    'floor_of' => ':floor поверх з :total',
    // The keys are the values of App\Enums\Condition
    'unknown' => [
        'price' => 'Ціна: не вдалося порівняти з бюджетом',
        'rooms' => 'Кімнати: не вказано',
        'floor' => 'Поверх: не вказано',
        'not last floor' => 'Чи останній поверх: не вказано',
        'area' => 'Площа: не вказано',
        'place' => 'Місце: не вдалося порівняти з пошуком',
    ],
    // The keys are the values of App\Enums\DistrictDoubt
    'district' => [
        'in text' => 'Район «:district» названо лише в тексті оголошення',
        'nearby' => 'Район «:district» названо в сусідніх будинках, а не в цьому',
        'unconfirmed' => 'Район: не вдалося підтвердити',
    ],
    'wish' => [
        'quote' => ':wish: «:quote»',
        'unknown' => ':wish: не вказано',
        // The model did not answer several times in a row
        'unchecked' => ':wish: не вдалося перевірити',
    ],
    'owner' => ':site · власник',
    'term' => 'Зверніть увагу на строк: «:quote»',
    'open' => 'Відкрити на :site',
    'more_photos' => 'Більше фото',
    'photos_gone' => 'Цих фото вже немає',
    'photos_failed' => 'Не вдалося завантажити фото. Їх видно в оголошенні на :site.',
    // An invented flat for people without an invite
    'sample' => [
        'intro' => 'Ось приклад картки. Квартира вигадана:',
        'address' => 'вул. Генуезька · Аркадія',
        'description' => 'Можна з тваринами. Здається до 15 травня',
        'wishes' => ['cat' => 'Можна з котом', 'dishwasher' => 'Посудомийна машина'],
        'quote' => 'Можна з тваринами',
    ],
];
