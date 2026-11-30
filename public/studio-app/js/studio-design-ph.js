/*
 * DS AXIS Studio: Post designer templates for Philippine celebrations:
 * national holidays, Christmas from the Ber months to Rizal Day, festivals
 * (Sinulog, Panagbenga, Pahiyas, Kadayawan, MassKara), family days, Eid, and
 * a holiday notice, a Christmas countdown and a double-day sale that date
 * themselves.
 *
 * Each celebration knows when it next falls (fixed dates, "2nd Sunday of May",
 * Easter, the lunar new year and the Eids from the browser's own Chinese and
 * Islamic calendars), so the gallery lists what is coming up first. Holidays
 * of remembrance (Holy Week, Undas, the heroes' days) get a quiet layout: no
 * confetti, no selling. The flag itself is never drawn (RA 8491 keeps it out
 * of advertising): patriotic days use the sun and stars and the national
 * colours instead.
 */
(function () {
    'use strict';

    const D = window.Studio.D;
    const { T, HEAD, SUB, LABEL, BUTTON, S, DECO, LOGO, LOGOC, WEB, PAGE, geo, stack, column, CAL } = D.B;
    const MONTHS = D.MONTHS || ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    const DAY = 864e5;

    // ------------------------------------------------------------------
    // Dates
    // ------------------------------------------------------------------

    const day0 = (d) => new Date(d.getFullYear(), d.getMonth(), d.getDate());
    function nth(y, m, weekday, n) {
        if (n > 0) {
            const first = new Date(y, m - 1, 1);
            return new Date(y, m - 1, 1 + ((weekday - first.getDay() + 7) % 7) + (n - 1) * 7);
        }
        const last = new Date(y, m, 0);
        return new Date(y, m - 1, last.getDate() - ((last.getDay() - weekday + 7) % 7));
    }
    function easter(y) {
        const a = y % 19, b = Math.floor(y / 100), c = y % 100, d = Math.floor(b / 4), e = b % 4;
        const f = Math.floor((b + 8) / 25), g = Math.floor((b - f + 1) / 3), h = (19 * a + b - d - g + 15) % 30;
        const i = Math.floor(c / 4), k = c % 4, l = (32 + 2 * e + 2 * i - h - k) % 7, m = Math.floor((a + 11 * h + 22 * l) / 451);
        const month = Math.floor((h + l - 7 * m + 114) / 31), dd = ((h + l - 7 * m + 114) % 31) + 1;
        return new Date(y, month - 1, dd);
    }
    const cache = {};
    /** The day of another calendar (chinese / islamic-umalqura) in a Gregorian year, from the browser's Intl. */
    function otherCalendar(cal, y, month, dayOf) {
        const key = cal + y + '-' + month + '-' + dayOf;
        if (key in cache) return cache[key];
        let found = null;
        try {
            const f = new Intl.DateTimeFormat('en-u-ca-' + cal, { month: 'numeric', day: 'numeric' });
            for (let d = new Date(y, 0, 1); d.getFullYear() === y; d = new Date(d.getFullYear(), d.getMonth(), d.getDate() + 1)) {
                const p = f.formatToParts(d);
                const mm = (p.find((x) => x.type === 'month') || {}).value, dd = (p.find((x) => x.type === 'day') || {}).value;
                if (String(mm) === String(month) && Number(dd) === dayOf) {
                    found = d;
                    break;
                }
            }
        } catch (e) {
            found = null;
        }
        cache[key] = found;
        return found;
    }
    // the lunar new year from the almanac (the browser's Chinese calendar is a day off in some years, like 2027)
    const LUNAR_NEW_YEAR = { 2025: [1, 29], 2026: [2, 17], 2027: [2, 6], 2028: [1, 26], 2029: [2, 13], 2030: [2, 3], 2031: [1, 23], 2032: [2, 11], 2033: [1, 31], 2034: [2, 19], 2035: [2, 8], 2036: [1, 28] };
    /** When a celebration falls in year y. */
    function occurs(c, y) {
        const r = c.when;
        if (!r) return null;
        if (r.md) return new Date(y, r.md[0] - 1, r.md[1]);
        if (r.nth) return nth(y, r.nth[0], r.nth[1], r.nth[2]);
        if (r.easter !== undefined) return new Date(easter(y).getTime() + r.easter * DAY);
        if (r.lunar) return LUNAR_NEW_YEAR[y] ? new Date(y, LUNAR_NEW_YEAR[y][0] - 1, LUNAR_NEW_YEAR[y][1]) : otherCalendar('chinese', y, r.lunar[0], r.lunar[1]);
        if (r.hijri) return otherCalendar('islamic-umalqura', y, r.hijri[0], r.hijri[1]);
        return null;
    }
    /** The next time it falls (or the one going on now, for a month-long celebration). */
    function nextOf(c, today) {
        const t = day0(today || new Date());
        for (let y = t.getFullYear() - 1; y <= t.getFullYear() + 1; y++) {
            const d = occurs(c, y);
            if (!d) continue;
            const end = new Date(d.getTime() + ((c.span || 1) - 1) * DAY);
            if (end >= t) return d;
        }
        return null;
    }
    const ord = (n) => n + (n % 100 >= 11 && n % 100 <= 13 ? 'th' : ['th', 'st', 'nd', 'rd'][n % 10] || 'th');
    const longDate = (d) => MONTHS[d.getMonth()] + ' ' + d.getDate();
    const shortDate = (d) => MONTHS[d.getMonth()].slice(0, 3) + ' ' + d.getDate();
    const WEEKDAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    /** "{date}", "{year}", "{next}" (the year after), "{ordinal}" (years since c.since) in a text. */
    function fill(text, c, d) {
        const y = d.getFullYear();
        return String(text || '')
            .replace(/\{date\}/g, longDate(d))
            .replace(/\{DATE\}/g, longDate(d).toUpperCase())
            .replace(/\{year\}/g, String(y))
            .replace(/\{next\}/g, String(y + 1))
            .replace(/\{ordinal\}/g, c.since ? ord(y - c.since) : '')
            .replace(/\{ORDINAL\}/g, c.since ? ord(y - c.since).toUpperCase() : '');
    }

    // ------------------------------------------------------------------
    // The celebrations
    // ------------------------------------------------------------------

    const FLAG = ['#fcd116', '#0038a8', '#ce1126', '#ffffff'];
    const XMAS = ['#d62839', '#f4b41a', '#1f8a4c', '#ffffff'];
    const PARTY = ['#f5c518', '#ff4f86', '#22d3ee', '#8b5cf6', '#ffffff'];
    const LOVE = ['#ff4d6d', '#ff8fab', '#c9184a', '#ffd6e0'];
    const BLOOM = ['#ff8fab', '#ffd166', '#c77dff', '#ff6b6b', '#ffffff'];
    const FIESTA = ['#e63946', '#fcd116', '#0038a8', '#2a9d8f', '#ff8fab'];
    const HARVEST = ['#e2b93b', '#4f8a2b'];

    // tone: festive (big art, confetti feel) | proud (the sun and stars) | quiet (remembrance: soft art, no selling)
    const LIST = [
        { key: 'newyear', name: 'New Year', when: { md: [1, 1] }, tone: 'festive', motif: 'fireworks', colors: PARTY, big: '{year}',
            label: 'HAPPY NEW YEAR', head: 'Manigong *Bagong Taon*!', sub: { default: 'Cheers to a brighter {year}. Salamat for being with {brand}!', anee: 'Here\'s to a bigger harvest in {year}. Manigong Bagong Taon, mga magsasaka!', dragonscale: 'New year, new boards, more game nights. Happy {year}!', johntugare: 'Here\'s to working smarter, not harder, in {year}.', salpakan: 'New year, new season. See you on the board, Generals!' },
            ai: 'New Year greeting (Bagong Taon, January 1)', off: true },
        { key: 'sinulog', name: 'Sinulog', when: { nth: [1, 0, 3] }, tone: 'festive', motif: 'confetti', colors: ['#d62828', '#fcd116', '#ffffff', '#1f8a4c'],
            label: 'SINULOG FESTIVAL · CEBU', head: 'Pit *Señor*!', sub: 'Viva Señor Santo Niño! Happy Sinulog from all of us at {brand}.', ai: 'Sinulog festival greeting (Cebu, 3rd Sunday of January), "Pit Señor"' },
        { key: 'cny', name: 'Chinese New Year', when: { lunar: [1, 1] }, tone: 'festive', motif: 'lanterns', colors: ['#d62828', '#f6bd16'],
            label: 'CHINESE NEW YEAR', head: 'Kung Hei *Fat Choi*!', sub: 'Wishing you luck, health and prosperity in the new lunar year.', ai: 'Chinese New Year greeting for Filipino-Chinese friends', off: true },
        { key: 'panagbenga', name: 'Panagbenga', when: { md: [2, 1] }, span: 28, tone: 'festive', motif: 'flowers', colors: BLOOM,
            label: 'FLOWER FESTIVAL · BAGUIO', head: 'Happy *Panagbenga*!', sub: 'Baguio\'s season of blooming is here. Enjoy the flowers!', ai: 'Panagbenga flower festival greeting (Baguio, February)' },
        { key: 'valentines', name: "Valentine's Day", when: { md: [2, 14] }, tone: 'festive', motif: 'hearts', colors: LOVE,
            label: 'FEBRUARY 14', head: 'Happy *Valentine\'s* Day!', sub: 'Spread the love today, and every day. 💛', ai: "Valentine's Day greeting" },
        { key: 'edsa', name: 'EDSA People Power', when: { md: [2, 25] }, since: 1986, tone: 'proud', motif: 'sun', colors: FLAG,
            label: 'FEBRUARY 25', head: 'Remembering *EDSA*', sub: 'The {ordinal} anniversary of the People Power Revolution, when Filipinos stood together in peace.', ai: 'EDSA People Power anniversary, a calm and respectful remembrance, no selling' },
        { key: 'womens', name: "Women's Month", when: { md: [3, 1] }, span: 31, tone: 'festive', motif: 'flowers', colors: ['#9b5de5', '#f15bb5', '#fee440', '#ffffff'],
            label: 'MARCH · WOMEN\'S MONTH', head: 'Happy *Women\'s* Month!', sub: 'To every Filipina who leads, builds and inspires: salamat.', ai: "National Women's Month (March) greeting celebrating Filipinas" },
        { key: 'holyweek', name: 'Holy Week', when: { easter: -3 }, span: 4, tone: 'quiet', motif: 'light', colors: ['#f2c14e'],
            label: 'MAHAL NA ARAW', head: 'A *blessed* Holy Week', sub: 'May this Semana Santa bring you peace, reflection and time with family.', ai: 'Holy Week (Mahal na Araw) message, quiet and respectful, no selling', off: true },
        { key: 'easter', name: 'Easter Sunday', when: { easter: 0 }, tone: 'festive', motif: 'flowers', colors: ['#ffd166', '#ff8fab', '#c77dff', '#7bdff2'],
            label: 'EASTER SUNDAY', head: 'Happy *Easter*!', sub: 'Wishing you hope, joy and new beginnings.', ai: 'Easter Sunday greeting' },
        { key: 'kagitingan', name: 'Araw ng Kagitingan', when: { md: [4, 9] }, tone: 'proud', motif: 'sun', colors: FLAG,
            label: 'APRIL 9 · DAY OF VALOR', head: 'Araw ng *Kagitingan*', sub: 'We honour the courage of the Filipino and American soldiers of Bataan.', ai: 'Araw ng Kagitingan (Day of Valor, April 9), respectful tribute to the soldiers of Bataan, no selling', off: true },
        { key: 'labor', name: 'Labor Day', when: { md: [5, 1] }, tone: 'proud', motif: 'stars', colors: FLAG,
            label: 'MAY 1 · LABOR DAY', head: 'Mabuhay ang *manggagawang* Pilipino!', sub: 'Happy Labor Day to every Filipino worker, here and abroad.', ai: 'Labor Day (Araw ng Paggawa, May 1) tribute to Filipino workers and OFWs', off: true },
        { key: 'farmers', name: "Farmers' and Fisherfolk Month", when: { md: [5, 1] }, span: 31, tone: 'festive', motif: 'palay', colors: HARVEST,
            label: 'MAY · FARMERS\' AND FISHERFOLK MONTH', head: 'Salamat, mga *magsasaka* at mangingisda!', sub: { default: 'This month we honour the hands that feed the nation.', anee: 'Sa bawat butil, sa bawat ani: salamat. Mabuhay ang magsasakang Pilipino!' }, ai: "Farmers' and Fisherfolk Month (May) tribute" },
        { key: 'mothers', name: "Mother's Day", when: { nth: [5, 0, 2] }, tone: 'festive', motif: 'flowers', colors: BLOOM,
            label: 'MOTHER\'S DAY', head: 'Happy *Mother\'s* Day!', sub: 'To every nanay, mama and inay: thank you for everything. 💐', ai: "Mother's Day greeting (2nd Sunday of May)" },
        { key: 'pahiyas', name: 'Pahiyas', when: { md: [5, 15] }, tone: 'festive', motif: 'banderitas', colors: ['#e63946', '#fcd116', '#2a9d8f', '#ff8fab', '#f4a261'],
            label: 'PAHIYAS FESTIVAL · LUCBAN', head: 'Happy *Pahiyas*!', sub: 'Lucban\'s colourful thanks for a good harvest.', ai: 'Pahiyas harvest festival greeting (Lucban, Quezon, May 15)' },
        { key: 'flores', name: 'Flores de Mayo', when: { md: [5, 1] }, span: 31, tone: 'festive', motif: 'flowers', colors: ['#ffffff', '#ff8fab', '#ffd166', '#a0c4ff'],
            label: 'FLORES DE MAYO', head: 'Flores de *Mayo*', sub: 'Celebrating the month of flowers and the Santacruzan. 🌸', ai: 'Flores de Mayo and Santacruzan (May) greeting' },
        { key: 'independence', name: 'Independence Day', when: { md: [6, 12] }, since: 1898, tone: 'proud', motif: 'sun', colors: FLAG,
            label: 'JUNE 12 · {ORDINAL} INDEPENDENCE DAY', head: 'Maligayang Araw ng *Kalayaan*!', sub: 'Happy Independence Day, Philippines! Mabuhay ang Pilipino!', ai: 'Philippine Independence Day (Araw ng Kalayaan, June 12) greeting, proud and warm', off: true },
        { key: 'fathers', name: "Father's Day", when: { nth: [6, 0, 3] }, tone: 'festive', motif: 'stars', colors: ['#4361ee', '#4cc9f0', '#f5c518', '#ffffff'],
            label: 'FATHER\'S DAY', head: 'Happy *Father\'s* Day!', sub: 'To every tatay, papa and itay: salamat sa lahat. 💙', ai: "Father's Day greeting (3rd Sunday of June)" },
        { key: 'wika', name: 'Buwan ng Wika', when: { md: [8, 1] }, span: 31, tone: 'festive', motif: 'banderitas', colors: FIESTA,
            label: 'AGOSTO · BUWAN NG WIKA', head: 'Buwan ng *Wikang* Pambansa', sub: { default: 'Ipagmalaki ang wikang Filipino at ang ating mga katutubong wika.', salpakan: 'Laro ng Pinoy, wika ng Pinoy. Ipagmalaki natin!', dragonscale: 'Laro ng Pinoy, wika ng Pinoy. Ipagmalaki natin!' }, ai: 'Buwan ng Wika (August), celebrating the Filipino language, written in Filipino' },
        { key: 'kadayawan', name: 'Kadayawan', when: { nth: [8, 0, 3] }, tone: 'festive', motif: 'flowers', colors: ['#ff6b6b', '#ffd166', '#06d6a0', '#c77dff'],
            label: 'KADAYAWAN FESTIVAL · DAVAO', head: 'Madayaw! Happy *Kadayawan*!', sub: 'Davao\'s festival of thanksgiving for a bountiful harvest.', ai: 'Kadayawan festival greeting (Davao, August), thanksgiving for the harvest' },
        { key: 'ninoy', name: 'Ninoy Aquino Day', when: { md: [8, 21] }, since: 1983, tone: 'quiet', motif: 'light', colors: ['#f2c14e'],
            label: 'AUGUST 21', head: 'Ninoy Aquino *Day*', sub: 'Remembering Benigno "Ninoy" Aquino Jr. and his love for the Filipino.', ai: 'Ninoy Aquino Day (August 21), calm and non-partisan remembrance, no selling', off: true },
        { key: 'heroes', name: 'National Heroes Day', when: { nth: [8, 1, -1] }, tone: 'proud', motif: 'sun', colors: FLAG,
            label: 'NATIONAL HEROES DAY', head: 'Araw ng mga *Bayani*', sub: 'Saluting every Filipino hero, then and now.', ai: 'National Heroes Day (last Monday of August) tribute, no selling', off: true },
        { key: 'ber', name: 'Ber months', when: { md: [9, 1] }, tone: 'festive', motif: 'lights', colors: XMAS,
            label: 'SEPTEMBER 1', head: '*Ber months* na!', sub: 'Christmas in the Philippines starts now. Ready ka na ba? 🎄', ai: 'The start of the Ber months (September 1), when the Filipino Christmas season begins, playful' },
        { key: 'teachers', name: "Teachers' Day", when: { md: [10, 5] }, tone: 'festive', motif: 'stars', colors: ['#f5c518', '#ff6b6b', '#4cc9f0', '#ffffff'],
            label: 'OCTOBER 5 · TEACHERS\' DAY', head: 'Happy *Teachers\'* Day!', sub: 'Salamat po, mga guro, for every lesson that shaped us.', ai: "National Teachers' Day (October 5) thank-you to Filipino teachers" },
        { key: 'masskara', name: 'MassKara', when: { nth: [10, 0, 4] }, tone: 'festive', motif: 'confetti', colors: PARTY,
            label: 'MASSKARA FESTIVAL · BACOLOD', head: 'Happy *MassKara*!', sub: 'Bacolod, the City of Smiles, is celebrating! 🎭', ai: 'MassKara festival greeting (Bacolod, October)' },
        { key: 'halloween', name: 'Halloween', when: { md: [10, 31] }, tone: 'festive', motif: 'bats', colors: ['#2a1840', '#ffd27a', '#ff7a1a'],
            label: 'OCTOBER 31', head: 'Happy *Halloween*!', sub: 'Trick or treat? Have a spooky-fun night! 🎃', ai: 'Halloween greeting, playful' },
        { key: 'undas', name: 'Undas', when: { md: [11, 1] }, span: 2, tone: 'quiet', motif: 'candles', colors: ['#ffb347', '#f3e9d2'],
            label: 'NOVEMBER 1 · UNDAS', head: '*Undas*: we remember', sub: 'Today we light a candle for the loved ones who have gone ahead.', ai: "Undas (All Saints' and All Souls' Day), quiet remembrance, no selling", off: true },
        { key: 'rice', name: 'Rice Awareness Month', when: { md: [11, 1] }, span: 30, tone: 'festive', motif: 'palay', colors: HARVEST,
            label: 'NOVEMBER · NATIONAL RICE AWARENESS MONTH', head: 'Be *RICEponsible*!', sub: { default: 'Every grain is a farmer\'s hard work. Let\'s not waste rice.', anee: 'Every grain is a farmer\'s hard work. Plan well, harvest more, waste nothing.' }, ai: 'National Rice Awareness Month (November): do not waste rice, honour rice farmers' },
        { key: 'bonifacio', name: 'Bonifacio Day', when: { md: [11, 30] }, since: 1863, tone: 'proud', motif: 'sun', colors: FLAG,
            label: 'NOVEMBER 30', head: 'Araw ni *Bonifacio*', sub: 'Honouring Andrés Bonifacio, Father of the Philippine Revolution, on his {ordinal} birth anniversary.', ai: 'Bonifacio Day (November 30) tribute, no selling', off: true },
        { key: 'immaculate', name: 'Immaculate Conception', when: { md: [12, 8] }, tone: 'quiet', motif: 'light', colors: ['#a0c4ff', '#ffffff'],
            label: 'DECEMBER 8', head: 'Feast of the *Immaculate Conception*', sub: 'A blessed feast day to all who celebrate.', ai: 'Feast of the Immaculate Conception (December 8), respectful', off: true },
        { key: 'simbang', name: 'Simbang Gabi', when: { md: [12, 16] }, span: 9, tone: 'festive', motif: 'parol', colors: XMAS,
            label: 'DECEMBER 16 TO 24', head: 'Simbang *Gabi* na!', sub: 'Nine dawns of faith, family and bibingka. Blessed Simbang Gabi!', ai: 'Simbang Gabi (December 16 to 24, the dawn masses before Christmas)' },
        { key: 'nochebuena', name: 'Noche Buena', when: { md: [12, 24] }, tone: 'festive', motif: 'lights', colors: XMAS,
            label: 'DECEMBER 24', head: 'Merry *Noche Buena*!', sub: 'May your table be full and your home be warm tonight.', ai: 'Christmas Eve and Noche Buena (December 24) greeting', off: true },
        { key: 'christmas', name: 'Christmas', when: { md: [12, 25] }, tone: 'festive', motif: 'parol', colors: XMAS,
            label: 'DECEMBER 25', head: 'Maligayang *Pasko*!', sub: { default: 'Thank you for a wonderful year. Merry Christmas from all of us at {brand}!', anee: 'Salamat sa bawat ani ngayong taon. Maligayang Pasko mula sa Anee!', dragonscale: 'Thanks for every game night this year. Merry Christmas from Dragon Scale Games!', johntugare: 'Thank you to every client and partner. Merry Christmas and a bright year ahead!', salpakan: 'Salute, Generals! Merry Christmas from the Salpakan Tactics! team.' },
            ai: 'Christmas (Pasko, December 25) greeting, warm and festive', off: true },
        { key: 'rizal', name: 'Rizal Day', when: { md: [12, 30] }, tone: 'proud', motif: 'sun', colors: FLAG,
            label: 'DECEMBER 30', head: '*Rizal* Day', sub: 'Honouring Dr. José Rizal, whose pen woke a nation.', ai: 'Rizal Day (December 30) tribute, respectful, no selling', off: true },
        { key: 'nye', name: "New Year's Eve", when: { md: [12, 31] }, tone: 'festive', motif: 'fireworks', colors: PARTY, big: '{next}',
            label: 'DECEMBER 31', head: 'Salubungin natin ang *{next}*!', sub: 'Celebrate safely tonight. Ingat sa paputok! 🎆', ai: "New Year's Eve (December 31) greeting, celebrate safely", off: true },
        { key: 'eidfitr', name: "Eid'l Fitr", when: { hijri: [10, 1] }, tone: 'festive', motif: 'crescent', colors: ['#e9b949', '#ffffff'],
            label: 'EID\'L FITR', head: 'Eid *Mubarak*!', sub: 'Wishing our Muslim brothers and sisters a blessed Eid\'l Fitr.', ai: "Eid'l Fitr greeting for Filipino Muslims (the date is set yearly)", off: true, approx: true },
        { key: 'eidadha', name: "Eid'l Adha", when: { hijri: [12, 10] }, tone: 'festive', motif: 'crescent', colors: ['#e9b949', '#ffffff'],
            label: 'EID\'L ADHA', head: 'Eid *Mubarak*!', sub: 'Wishing our Muslim brothers and sisters a blessed Eid\'l Adha.', ai: "Eid'l Adha greeting for Filipino Muslims (the date is set yearly)", off: true, approx: true },
        { key: 'fiesta', name: 'Town fiesta', when: null, tone: 'festive', motif: 'banderitas', colors: FIESTA,
            label: 'PISTA NG BAYAN', head: 'Happy *Fiesta*!', sub: 'Masaganang pista sa inyong lahat! See you at the plaza.', ai: 'Town fiesta (pista ng bayan) greeting' },
    ];

    const PIECE = { parol: 1, sun: 1, lanterns: 1, crescent: 1, candles: 1, light: 1, bats: 1, palay: 1 };
    const BAND = { banderitas: 1, lights: 1 };

    /** The art for a celebration: across the top (flags, lights), a centrepiece, or scattered. */
    function art(g, c, land, short) {
        const name = { parol: 'Parol', sun: 'Sun and stars', lanterns: 'Lanterns', crescent: 'Crescent moon', candles: 'Candles', light: 'Soft light', bats: 'Moon and bats', palay: 'Palay', banderitas: 'Banderitas', lights: 'Christmas lights', confetti: 'Confetti', fireworks: 'Fireworks', hearts: 'Hearts', flowers: 'Flowers', stars: 'Stars' }[c.motif] || 'Decoration';
        const base = { name, deco: c.motif, colors: c.colors.slice() };
        const quiet = c.tone === 'quiet';
        if (land) {
            if (BAND[c.motif]) return { layer: DECO(Object.assign(base, { x: 0, y: 0, w: 1, h: 0.3 })), top: 0.3 };
            return { layer: DECO(Object.assign(base, { x: 0.56, y: 0.08, w: 0.4, h: 0.84 })), right: true };
        }
        if (BAND[c.motif]) {
            const h = g.tall ? 0.2 : 0.24;
            return { layer: DECO(Object.assign(base, { x: 0, y: 0, w: 1, h })), top: h };
        }
        if (PIECE[c.motif]) {
            const h = quiet ? (g.tall ? 0.28 : 0.28) : (g.tall ? 0.34 : 0.34);
            const w = Math.min(0.7, g.sq(1) > 1 ? 0.6 : 0.64);
            return { layer: DECO(Object.assign(base, { x: (1 - w) / 2, y: 0.03, w, h })), top: h + 0.02 };
        }
        const h = short ? (g.tall ? 0.2 : 0.18) : g.tall ? 0.3 : 0.3;
        return { layer: DECO(Object.assign(base, { x: 0.02, y: 0.01, w: 0.96, h })), top: h };
    }

    function greeting(c) {
        return {
            label: c.name,
            hint: c.when ? 'PH celebration' : 'Any day',
            ai: c.ai,
            when: (today) => nextOf(c, today),
            span: c.span || 1,
            approx: !!c.approx,
            make(W, H, s) {
                const g = geo(W, H);
                const d = nextOf(c, new Date()) || new Date();
                const sub = typeof c.sub === 'object' ? (c.sub[s.themeKey] || c.sub.default) : c.sub;
                const quiet = c.tone === 'quiet';
                const a = art(g, c, g.land, !!c.big);
                const words = [LABEL({ text: fill(c.label, c, d) })];
                if (c.big) words.push(T({ name: 'Year', role: 'number', text: '*' + fill(c.big, c, d) + '*', size: g.land ? 110 : g.tall ? 170 : 140, weight: 900, lh: 0.95, gap: 14 }));
                words.push(HEAD({ text: fill(c.head, c, d), size: quiet ? (g.land ? 80 : g.tall ? 98 : 78) : c.big ? (g.land ? 74 : g.tall ? 96 : 76) : (g.land ? 90 : g.tall ? 112 : 90), gap: c.big ? 24 : 30 }));
                words.push(SUB({ text: fill(sub, c, d), size: g.land ? 38 : g.tall ? 42 : 36, gap: 26 }));
                if (a.right) {
                    column(words, g.M, 0.46, [0.16, 0.8], { g });
                    return { bg: PAGE, layers: [a.layer, ...words, LOGO({ x: g.M, y: 0.84, w: 0.36, size: 40 })] };
                }
                return stack(W, H, { top: words }, { align: 'center', deco: a.layer, web: true, vc: [a.top + 0.03, g.tall ? 0.83 : g.land ? 0.77 : 0.8] });
            },
        };
    }

    const DEFS = {};
    LIST.forEach((c) => (DEFS['ph_' + c.key] = greeting(c)));

    // ------------------------------------------------------------------
    // Posts that date themselves
    // ------------------------------------------------------------------

    /** The next holiday the office is closed for (from the list above). */
    function nextDayOff(today) {
        let best = null;
        LIST.filter((c) => c.off).forEach((c) => {
            const d = nextOf(c, today);
            if (d && (!best || d < best.d)) best = { c, d };
        });
        return best;
    }

    DEFS.ph_notice = {
        label: 'Holiday notice', hint: 'Closed for the next holiday',
        ai: 'Holiday notice: the business is closed for the coming Philippine holiday, then back the next working day',
        when: (today) => (nextDayOff(today) || {}).d || null,
        make(W, H, s) {
            const g = geo(W, H);
            const n = nextDayOff(new Date()) || { c: LIST[0], d: new Date() };
            let back = new Date(n.d.getTime() + DAY * Math.max(1, n.c.span || 1));
            if (back.getDay() === 0) back = new Date(back.getTime() + DAY);
            const cal = CAL({ name: 'Calendar', year: n.d.getFullYear(), month: n.d.getMonth() + 1, marks: String(n.d.getDate()), size: g.land ? 22 : g.tall ? 30 : 22, wf: g.land ? 1 : g.tall ? 0.8 : 0.56 });
            return stack(W, H, {
                top: [LABEL({ text: 'HOLIDAY NOTICE' }), HEAD({ text: 'We\'re *closed* on ' + WEEKDAYS[n.d.getDay()] + ', ' + shortDate(n.d), size: g.land ? 56 : 62 }), SUB({ text: 'For ' + n.c.name + '. We\'ll be back on ' + WEEKDAYS[back.getDay()] + ', ' + shortDate(back) + '.', size: 32 })],
                body: [cal],
            }, { split: 0.44, align: g.land ? 'left' : 'center', centerBody: true, deco: DECO({ name: 'Decoration', deco: 'stars', x: 0.62, y: 0.01, w: 0.36, h: g.sq(0.36) * 0.5 }), vc: g.land ? undefined : [0.08, g.tall ? 0.86 : 0.86] });
        },
    };

    DEFS.ph_xmascount = {
        label: 'Christmas countdown', hint: 'Days to go until Pasko',
        ai: 'A countdown to Christmas in the Philippines (the Ber months), playful',
        // the Ber months: from September 1 to Christmas
        when: (today) => {
            const t = day0(today || new Date());
            return new Date(t.getFullYear() + (t > new Date(t.getFullYear(), 11, 25) ? 1 : 0), 8, 1);
        },
        span: 116,
        make(W, H, s) {
            const g = geo(W, H);
            const t = day0(new Date());
            let x = new Date(t.getFullYear(), 11, 25);
            if (t > x) x = new Date(t.getFullYear() + 1, 11, 25);
            const days = Math.round((x - t) / DAY);
            const lights = DECO({ name: 'Christmas lights', deco: 'lights', colors: XMAS.slice(), x: 0, y: 0, w: 1, h: g.land ? 0.28 : g.tall ? 0.16 : 0.22 });
            return stack(W, H, {
                top: [
                    LABEL({ text: 'CHRISTMAS COUNTDOWN' }),
                    T({ name: 'Days', role: 'number', text: '*' + (days || 'Today!') + '*', size: g.land ? 170 : g.tall ? 300 : 260, weight: 900, lh: 0.95, gap: 12 }),
                    T({ name: 'Unit', text: days === 1 ? 'DAY TO CHRISTMAS' : days ? 'DAYS TO CHRISTMAS' : 'MALIGAYANG PASKO', size: g.land ? 36 : 44, weight: 800, upper: true, ls: 0.16, hl: '', gap: 4 }),
                    HEAD({ text: 'Paskong-*Pasko* na!', size: g.land ? 60 : 72, gap: 34 }),
                ],
            }, { align: 'center', deco: lights, web: true, vc: [lights.h + 0.03, g.tall ? 0.83 : g.land ? 0.77 : 0.8] });
        },
    };

    DEFS.ph_doubleday = {
        label: 'Double-day sale', hint: '9.9, 10.10, 11.11, 12.12...',
        ai: 'A double-day online sale (like 11.11 or 12.12) for Filipino shoppers',
        when: (today) => {
            const t = day0(today || new Date());
            for (let m = t.getMonth() + 1; m <= 12; m++) if (new Date(t.getFullYear(), m - 1, m) >= t) return new Date(t.getFullYear(), m - 1, m);
            return new Date(t.getFullYear() + 1, 0, 1);
        },
        make(W, H, s) {
            const g = geo(W, H);
            const d = DEFS.ph_doubleday.when(new Date());
            const dd = (d.getMonth() + 1) + '.' + d.getDate();
            const bw = g.land ? 0.3 : g.tall ? 0.62 : 0.5;
            const burst = S({ name: 'Burst', shape: 'burst', fill: 'k.btn', kitOutline: true, shadow: true, rot: -6, w: bw, h: g.sq(bw), x: (1 - bw) / 2 });
            const grow = g.land ? 1.2 : g.tall ? 1.08 : 1;
            const size = g.land ? 96 : 130;
            const num = T({ name: 'Date', role: 'number', text: dd, x: burst.x, w: bw, size, weight: 900, color: 'k.btnInk', hl: '', align: 'center', lh: 1, rot: -6, with: burst.id });
            const words = [HEAD({ text: '*' + dd + '* Sale!', size: g.land ? 66 : 80 }), SUB({ text: 'Big deals, one day only. See you on ' + longDate(d) + '!', size: 34 }), BUTTON({ text: (s.saleCta || 'Shop now') })];
            if (g.land) {
                Object.assign(burst, { x: 0.6, y: 0.5 - g.sq(bw) / 2 });
                num.x = burst.x;
                num.y = burst.y + g.sq(bw) / 2 - g.fy(size * grow * 0.5);
                column(words, g.M, 0.46, g.VC, { g });
                return { bg: PAGE, layers: [DECO({ name: 'Confetti', deco: 'confetti', x: 0.5, y: 0, w: 0.5, h: 1, colors: PARTY.slice() }), LOGO({ x: g.M, y: 0.07, w: 0.3, size: 36 }), ...words, burst, num] };
            }
            Object.assign(burst, { y: g.tall ? 0.12 : 0.07, vcenter: g.tall ? [0.1, 0.86] : [0.06, 0.86] });
            num.y = burst.y + g.sq(bw) / 2 - g.fy(size * grow * 0.5);
            column(words, g.M, g.CW, null, { g, center: true, after: burst });
            words[0].gap = 40;
            return { bg: PAGE, layers: [DECO({ name: 'Confetti', deco: 'confetti', x: 0, y: 0, w: 1, h: g.tall ? 0.4 : 0.48, colors: PARTY.slice() }), burst, num, ...words, LOGOC(g, { y: g.tall ? 0.92 : 0.915, size: 36 })] };
        },
    };

    D.addTemplates('ph', DEFS);

    /** Gallery helper: when a template's day is, and how far off ("Dec 25 · in 24 days"). */
    D.whenOf = function (key, today) {
        const t = D.TEMPLATES[key];
        if (!t || !t.when) return null;
        const d = t.when(today || new Date());
        if (!d) return null;
        const now = day0(today || new Date());
        const days = Math.round((day0(d) - now) / DAY);
        const span = t.span || 1;
        let text;
        if (days <= 0 && days > -span) text = span > 1 ? 'Now' : 'Today';
        else if (days === 1) text = 'Tomorrow';
        else if (days < 31) text = 'In ' + days + ' days';
        else text = shortDate(d);
        if (t.approx) text = 'About ' + (days > 1 && days < 31 ? shortDate(d) : text);
        return { date: d, days, text: (days > 1 && days < 31 && !t.approx ? shortDate(d) + ' · ' : '') + text };
    };
})();
