"""Wysyłka zaproszeń do kin przez Brevo (uruchamiana ręcznie z GitHub Actions).
Lista adresów: dane/zaproszenia.csv.enc (odszyfrowana w Actions do zaproszenia.csv). Każde kino dostaje swój link ?kino=KOD."""
import csv, hashlib, hmac, json, os, sys, time, urllib.parse, urllib.request, urllib.error

KLUCZ = os.environ['BREVO_KLUCZ']
TRYB = os.environ.get('TRYB', 'test')
TEST = [a.strip() for a in os.environ.get('ADRESY_TESTOWE', '').replace(';', ',').split(',') if a.strip()]
OD, ILE = int(os.environ.get('OD') or 1), int(os.environ.get('ILE') or 10000)
TEMAT = os.environ.get('TEMAT') or 'Konkurs GRAJ Z M2 FILMS: zgłoście swoje kino'
NADAWCA = {'name': os.environ.get('NADAWCA_NAZWA') or 'M2 Films', 'email': os.environ.get('NADAWCA') or 'konkurs@m2films-konkurs.pl'}
SZABLON = os.environ.get('SZABLON') or 'zaproszenie.html'   # z harmonogramu albo z formularza
def wczytaj(nazwa): return open('wysylka/szablony/' + os.path.basename(nazwa), encoding='utf-8').read()
html = wczytaj(SZABLON)
rows = list(csv.DictReader(open('zaproszenia.csv', encoding='utf-8-sig'), delimiter=';'))
print(f'Lista: {len(rows)} adresów')

def brevo(versions):
    body = {'sender': NADAWCA, 'subject': TEMAT, 'htmlContent': wczytaj(SZABLON), 'messageVersions': versions}
    body['tags'] = [os.environ.get('TAG') or {'test': 'test-zaproszenia'}.get(TRYB, 'zaproszenie-01-12')]
    if os.environ.get('ODPOWIEDZ_NA'): body['replyTo'] = {'email': os.environ['ODPOWIEDZ_NA']}
    req = urllib.request.Request(os.environ.get('BREVO_URL', 'https://api.brevo.com/v3/smtp/email'), data=json.dumps(body).encode(), method='POST',
                                 headers={'api-key': KLUCZ, 'Content-Type': 'application/json', 'Accept': 'application/json'})
    # ponawiamy tylko „za dużo zapytań” (429: Brevo nic nie przyjął); przy innych błędach stop, żeby nie wysłać dwa razy
    for proba in range(4):
        try:
            with urllib.request.urlopen(req, timeout=60) as r: return r.status
        except urllib.error.HTTPError as e:
            print('Brevo błąd', e.code, e.read().decode()[:500])
            if e.code != 429: return None
        except Exception as e:
            print('Brak odpowiedzi Brevo:', e); return None
        time.sleep(15 * (proba + 1))
    return None

def brevo_events(event, tag=None):
    """adresy (małe litery), przy których Brevo zapisał zdarzenie; tag=None: wszystkie maile konkursu (zaproszenia, przypomnienia, potwierdzenia)"""
    out, off = set(), 0
    base = os.environ.get('BREVO_API', 'https://api.brevo.com/v3')
    od = max(time.strftime('%Y-%m-%d', time.gmtime(time.time() - 89 * 86400)), '2026-12-01')   # Brevo trzyma zdarzenia ograniczony czas
    while True:
        q = {'event': event, 'limit': 2500, 'offset': off, 'startDate': od, 'endDate': time.strftime('%Y-%m-%d')}
        if tag: q['tags'] = tag
        req = urllib.request.Request(base + '/smtp/statistics/events?' + urllib.parse.urlencode(q), headers={'api-key': KLUCZ, 'Accept': 'application/json'})
        for proba in range(8):   # Brevo ogranicza liczbę zapytań o statystyki: przy 429 czekamy i ponawiamy
            try:
                with urllib.request.urlopen(req, timeout=60) as r: ev = json.load(r).get('events', [])
                break
            except urllib.error.HTTPError as e:
                if e.code != 429 or proba == 7: raise
                czekaj = int(e.headers.get('Retry-After') or 0) or 10 * (proba + 1)
                print(f'Brevo: za dużo zapytań, czekam {czekaj} s'); time.sleep(czekaj)
        time.sleep(1.5)
        out |= {e['email'].lower() for e in ev if e.get('email')}
        if len(ev) < 2500: return out
        off += 2500

def zgloszone():
    """kina, które już się zgłosiły (potwierdzone albo czekają na link), ze strony konkursu"""
    url = os.environ.get('SITE', 'https://m2films-konkurs.pl') + '/panel-m2?zgloszone=1'
    tok = hmac.new(KLUCZ.encode(), b'zgloszone', hashlib.sha256).hexdigest()
    for n in range(4):
        try:
            with urllib.request.urlopen(urllib.request.Request(url, headers={'X-Piesiul-Klucz': tok}), timeout=40) as r:
                return {(c, k) for c, k in json.load(r)['zgloszone']}
        except Exception as e:
            print('Strona nie odpowiada:', e); time.sleep(15 * (n + 1))
    sys.exit('Nie udało się pobrać listy zgłoszonych kin ze strony, przypomnienie NIE wysłane')

# harmonogram uzgodniony z M2 (3.12): data -> temat; wysyłka o 10:00 z GitHub Actions (schedule)
HARMONOGRAM = {   # data: (temat, szablon) — treści od M2 (PDF 9.12); w styczniu i lutym powtórki z grudnia
    '2026-12-10': ('Wygraj ekspres do kawy dla swojego kina z M2 Films', 'podbicie-1012.html'),
    '2026-12-17': ('Grajcie PIESIULA i zawalczcie o ekspres do kawy', 'podbicie-1712.html'),
    '2026-12-22': ('Świąteczny prezent dla Waszego kina? Ekspres od M2 Films', 'podbicie-2212.html'),
    '2027-01-07': ('PIESIUL już jutro w kinach! Zgłoś kino do konkursu', 'zaproszenie.html'),
    '2027-01-21': ('Ferie z PIESIULEM: jeszcze możesz wygrać ekspres do kawy', 'podbicie-1012.html'),
    '2027-02-04': ('Ranking rusza, dołącz do konkursu GRAJ Z M2 FILMS', 'podbicie-1712-luty.html'),
    '2027-02-18': ('Ostatnia szansa: zgłoszenia do 27 lutego', 'podbicie-2212-luty.html'),
}
os.environ['TZ'] = 'Europe/Warsaw'; time.tzset()
DZIS = os.environ.get('DZIS_TEST') or time.strftime('%Y-%m-%d')   # DZIS_TEST tylko do testów lokalnych
# dni, w które wysyłkę uruchamia agencja o ustalonej godzinie (gałąź wysylka-teraz); automatyczny harmonogram wtedy nic nie robi
RECZNIE = {'2026-12-10'}   # 10.12: wysyłka o 14:03 na prośbę Daniela
if TRYB == 'harmonogram' and os.environ.get('GITHUB_EVENT_NAME') == 'schedule' and DZIS in RECZNIE:
    print(f'{DZIS}: dziś wysyłka startuje ręcznie o ustalonej godzinie, harmonogram pomija.'); sys.exit(0)
if TRYB == 'harmonogram':
    if DZIS not in HARMONOGRAM: print(f'{DZIS}: nie ma dziś przypomnienia w harmonogramie.'); sys.exit(0)
    TRYB, (TEMAT, SZABLON) = 'przypomnienie', HARMONOGRAM[DZIS]
    os.environ['POTWIERDZENIE'] = 'WYSYŁAM'
    print(f'Harmonogram {DZIS}: przypomnienie, temat „{TEMAT}”, szablon {SZABLON}')

if TRYB in ('przypomnienie', 'przypomnienie-podglad'):
    if TEMAT == 'Konkurs GRAJ Z M2 FILMS: zgłoście swoje kino': TEMAT = HARMONOGRAM.get(DZIS, ('Wygraj ekspres do kawy dla swojego kina z M2 Films',))[0]
    TAG = 'przypomnienie-' + DZIS; os.environ['TAG'] = TAG
    # do wszystkich kin z listy M2, które jeszcze się nie zgłosiły; bez odbitych, zablokowanych, spamu i osób, które odpisały NIE
    bad = brevo_events('hardBounces') | brevo_events('blocked') | brevo_events('spam') | brevo_events('unsubscribed')
    wyk = set()
    if os.path.exists('wykluczone.txt'):
        wyk = {l.strip().lower() for l in open('wykluczone.txt', encoding='utf-8') if '@' in l}
    reg = zgloszone()
    kina = {}
    for r in rows: kina.setdefault((r['MIASTO'], r['KINO']), []).append(r)
    cel = [r for key, rr in kina.items() if key not in reg for r in rr if r['EMAIL'].lower() not in bad | wyk]
    print(f'Zgłoszone kina: {len(reg)}, odbite/zablokowane/spam: {len(bad)}, wykluczone (NIE): {len(wyk)}')
    print(f'Przypomnienie dostanie {len({(r["MIASTO"], r["KINO"]) for r in cel})} kin ({len(cel)} adresów). Temat: {TEMAT}')
    if TRYB == 'przypomnienie-podglad':
        # statystyki wysyłek (same liczby, bez adresów: logi repo są publiczne)
        for tag in ['zaproszenie-01-12'] + ['przypomnienie-' + d for d in sorted(HARMONOGRAM) if d <= DZIS]:
            st = {e: len(brevo_events(e, tag)) for e in ('requests', 'delivered', 'opened', 'clicks', 'hardBounces', 'softBounces')}
            if st['requests'] or st['delivered']:
                print(f"Statystyki {tag}: wysłane {st['requests']}, doręczone {st['delivered']}, otwarte {st['opened']}, kliknięte {st['clicks']}, odbicia twarde {st['hardBounces']}, miękkie {st['softBounces']} (unikalne adresy)")
        sys.exit(0)
    if os.environ.get('POTWIERDZENIE') != 'WYSYŁAM': sys.exit('Wysyłka przypomnienia wymaga wpisania WYSYŁAM w potwierdzeniu')
    if brevo_events('requests', TAG): sys.exit(f'Przypomnienie z tagiem {TAG} już dziś wyszło, drugi raz nie wysyłam.')
    for i in range(0, len(cel), 100):
        chunk = cel[i:i + 100]
        if not brevo([{'to': [{'email': r['EMAIL']}], 'params': {'LINK': r['LINK'], 'KINO': r['KINO']}} for r in chunk]):
            print(f'::error::Przypomnienie przerwane po {i} adresach. NIE uruchamiaj ponownie bez sprawdzenia w Brevo (tag {TAG}).'); sys.exit(1)
        print(f'  wysłano {i + 1}–{i + len(chunk)}'); time.sleep(2)
    print(f'Gotowe: {len(cel)} maili, tag {TAG}.')
    with open(os.environ.get('GITHUB_STEP_SUMMARY', os.devnull), 'a', encoding='utf-8') as f:
        f.write(f'### Przypomnienie {DZIS}\n\nTemat: {TEMAT}\n\nWysłano {len(cel)} maili do {len({(r["MIASTO"], r["KINO"]) for r in cel})} kin, które jeszcze się nie zgłosiły (zgłoszonych: {len(reg)}).\n')
    sys.exit(0)

if TRYB == 'test':
    if not TEST: sys.exit('Podaj adresy testowe')
    r = rows[0]
    if not brevo([{'to': [{'email': a}], 'params': {'LINK': r['LINK'], 'KINO': r['KINO']}} for a in TEST]): sys.exit('Test nie wysłany')
    print(f'Wysłano test do {len(TEST)} adresów (link przykładowego kina: {r["KINO"]}, {r["MIASTO"]})')
    sys.exit(0)
if TRYB != 'wszystkie' or os.environ.get('POTWIERDZENIE') != 'WYSYŁAM':
    sys.exit('Wysyłka do kin wymaga trybu „wszystkie” i wpisania WYSYŁAM w potwierdzeniu')
part = rows[OD - 1:OD - 1 + ILE]
print(f'Wysyłam wiersze {OD}–{OD + len(part) - 1} ({len(part)} adresów)')
for i in range(0, len(part), 100):
    chunk = part[i:i + 100]
    if not brevo([{'to': [{'email': r['EMAIL']}], 'params': {'LINK': r['LINK'], 'KINO': r['KINO']}} for r in chunk]):
        print(f'::error::Wysyłka przerwana. Wysłano wiersze {OD}–{OD + i - 1}. Sprawdź w Brevo (Transactional → Logs), czy wiersze od {OD + i} nie wyszły, i uruchom ponownie z „od” = {OD + i}.')
        sys.exit(1)
    print(f'  wysłano {OD + i}–{OD + i + len(chunk) - 1}')
    time.sleep(2)
print('Gotowe. Jeśli limit Brevo przerwał wysyłkę, uruchom ponownie z „od” = pierwszy niewysłany wiersz.')
