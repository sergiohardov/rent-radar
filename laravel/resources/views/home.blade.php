<!doctype html>
<html lang="uk">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="description" content="Опишіть квартиру, яку шукаєте в Одесі або Києві. Rent Radar перевірить умови й надішле добірку в Telegram.">
    <title>Rent Radar — пошук квартири в Telegram</title>
    @vite('resources/css/app.css')
</head>
<body>
<header>
    <a href="/" class="logo" aria-label="Rent Radar">
        <svg width="39" height="39" viewBox="0 0 40 40" fill="none" stroke="currentColor" stroke-width="3" aria-hidden="true">
            <circle cx="20" cy="20" r="18"/><path d="M10 20l10-9 10 9v9H10z"/><path d="M20 20L34 6" stroke="#ff6743"/><circle cx="20" cy="20" r="3" fill="#ff6743" stroke="none"/>
        </svg>
        Rent Radar
    </a>
    <nav><a href="#how">Як це працює</a><a href="https://github.com/sergiohardov/rent-radar">GitHub ↗</a></nav>
</header>
<main>
    <section class="hero">
        <div>
            <p class="label"><i></i> Довгострокова оренда</p>
            <h1>Ви описуєте.<br>Радар <em>шукає.</em></h1>
            <p class="lead">Напишіть, де хочете жити, скільки готові платити й що для вас важливо. Бот надішле добірку та повідомить про нові квартири.</p>
            @if($bot)
                <a class="button" href="https://t.me/{{ $bot }}"><svg width="24" height="24" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M2 11 21 3q2-1 1 3l-3 15-7-5-4 3v-5l10-8-12 7z"/></svg>Відкрити в Telegram</a>
                <p class="note">Пошук доступний за запрошенням</p>
            @else
                <p class="note">Бот тимчасово недоступний</p>
            @endif
        </div>
        <div class="demo" aria-label="Приклад діалогу">
            <svg class="map" viewBox="0 0 560 560" preserveAspectRatio="xMidYMid slice" aria-hidden="true">
                <defs>
                    <pattern id="blocks" width="132" height="90" patternUnits="userSpaceOnUse" patternTransform="rotate(-24)">
                        <rect width="132" height="90" fill="#d9e6d7"/><path d="M0 0h132V90H0zM77 0v90M0 48h77" stroke="#f2f5e8" stroke-width="6" fill="none"/>
                        <path d="M13 13h48v20H13zM88 15h28v62H88zM14 60h46v17H14z" fill="#cbdcca"/>
                    </pattern>
                </defs>
                <rect width="560" height="560" fill="url(#blocks)"/>
                <path d="M410 -12Q297 122 419 195T601 402V-10" fill="#a3d5dc" stroke="#f7f6e8" stroke-width="10"/>
                <path d="M-15 404L153 331L344 -8M65 580L144 402L579 210" fill="none" stroke="#fffdf3" stroke-width="14"/>
                <g stroke="#398271" stroke-width="1.2" fill="none" opacity=".6"><circle cx="293" cy="300" r="247"/><circle cx="293" cy="300" r="187"/><circle cx="293" cy="300" r="112"/></g>
                <g fill="#fc6543" stroke="white" stroke-width="5"><circle cx="83" cy="176" r="10"/><circle cx="487" cy="390" r="10"/><circle cx="120" cy="491" r="10"/></g>
            </svg>
            <p class="prompt">Шукаю двокімнатну в Одесі до 18 000 грн. Маю кота. Бажано з балконом.</p>
            <article>
                <div class="room">
                    <svg viewBox="0 0 360 150" role="img" aria-label="Ілюстрація квартири із сонячною вітальнею">
                        <rect width="360" height="150" fill="#efd7ac"/><path d="M0 0h85v125L0 150z" fill="#d6b184"/><path d="M0 150l85-25h275v25" fill="#b48660"/>
                        <path d="M185 13h157v102H185z" fill="#9bcbd4"/><circle cx="300" cy="46" r="20" fill="#fff3bf"/>
                        <path d="M185 91l45-45 48 59 54-36 10 8v38H185" fill="#7ca695"/>
                        <path d="M185 13h157v102H185zM263 13v102" fill="none" stroke="#fff7dd" stroke-width="8"/>
                        <path d="M0 104L184 26v89l-62 35H0" fill="#fff1c7" opacity=".5"/>
                        <rect x="67" y="71" width="157" height="58" rx="14" fill="#b74934"/><rect x="58" y="94" width="178" height="38" rx="9" fill="#db6040"/>
                        <path d="M75 132v9m145-9v9" stroke="#493727" stroke-width="6"/><rect x="83" y="81" width="40" height="31" rx="7" fill="#ffdda1" transform="rotate(-9 100 96)"/>
                        <path d="M39 0v31" stroke="#292e24" stroke-width="3"/><path d="M12 52a27 24 0 0 1 54 0" fill="#305449"/>
                        <path d="M310 119q-40-5-40-39 33 0 40 39-17-38 7-60 20 25-7 60 13-42 42-31-12 30-42 31" fill="#285648"/>
                        <path d="M292 113h38l-6 30h-26" fill="#fff4db"/>
                    </svg>
                </div>
                <h2>16 500 грн <span>/ місяць</span></h2>
                <p>Одеса · 2 кімнати · 54 м² · 4 поверх</p>
                <ul><li>✓ &nbsp;З котом можна</li><li>– &nbsp;Про балкон не вказано</li></ul>
            </article>
            <small>Вигаданий приклад</small>
        </div>
    </section>
    <section id="how">
        <h2>Як це працює</h2>
        <ol>
            <li><b>01</b><h3>Напишіть боту</h3>Одного повідомлення українською або російською достатньо. Можна вказати район, вулицю чи ЖК.</li>
            <li><b>02</b><h3>Перевірте умови</h3>Бот покаже, як зрозумів запит. Виправте його словами чи кнопками та підтвердьте пошук.</li>
            <li><b>03</b><h3>Отримуйте картки</h3>До п’яти варіантів за раз. Натисніть «Ще» для наступної добірки. Нові збіги прийдуть автоматично.</li>
        </ol>
    </section>
    <section class="details">
        <h2>Що перевіряє радар</h2>
        <p>Ціну, площу та поверх перевіряє програма. Для побажань на кшталт «можна з котом» модель шукає підтвердження в описі. Якщо даних бракує, ви побачите позначку в картці.</p>
        <p>Перед переглядом уточніть у власника, чи вільна квартира. Навіть активне оголошення може застаріти.</p>
        @if($recent->isNotEmpty())
            <h3>Останні надсилання за київським часом</h3>
            @foreach($recent as $decision)
                <time>{{ $decision->sent_at->timezone('Europe/Kyiv')->format('d.m, H:i') }}</time>
            @endforeach
        @endif
    </section>
</main>
<footer>Rent Radar <a href="https://github.com/sergiohardov/rent-radar">Код на GitHub ↗</a></footer>
</body>
</html>
