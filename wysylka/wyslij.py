"""Wysyłka zaproszeń do kin przez Brevo (uruchamiana ręcznie z GitHub Actions).
Lista adresów: dane/zaproszenia.csv.enc (odszyfrowana w Actions do zaproszenia.csv). Każde kino dostaje swój link ?kino=KOD."""
import csv, json, os, sys, time, urllib.request, urllib.error

KLUCZ = os.environ['BREVO_KLUCZ']
TRYB = os.environ.get('TRYB', 'test')
TEST = [a.strip() for a in os.environ.get('ADRESY_TESTOWE', '').replace(';', ',').split(',') if a.strip()]
OD, ILE = int(os.environ.get('OD') or 1), int(os.environ.get('ILE') or 10000)
TEMAT = os.environ.get('TEMAT') or 'Konkurs GRAJ Z M2 FILMS: zgłoście swoje kino'
NADAWCA = {'name': os.environ.get('NADAWCA_NAZWA') or 'M2 Films', 'email': os.environ.get('NADAWCA') or 'konkurs@m2films-konkurs.pl'}
html = open('wysylka/zaproszenie.html', encoding='utf-8').read()
rows = list(csv.DictReader(open('zaproszenia.csv', encoding='utf-8-sig'), delimiter=';'))
print(f'Lista: {len(rows)} adresów')

def brevo(versions):
    body = {'sender': NADAWCA, 'subject': TEMAT, 'htmlContent': html, 'messageVersions': versions}
    body['tags'] = [os.environ.get('TAG') or ('test-zaproszenia' if TRYB == 'test' else 'zaproszenie-01-12')]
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
