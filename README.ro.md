# MIA POS Payment Gateway pentru OpenCart

Acceptați plăți în magazinul dvs. OpenCart prin sistemul de plăți MIA POS.

Versiunea 1.0.1

## Descriere

Acest plugin integrează MIA POS ca metodă de plată în magazinul dvs. OpenCart. MIA POS este un sistem de plată oferit de Finergy Tech care vă permite să acceptați plăți prin coduri QR și solicitări de plată directe.

### Funcționalități

- Acceptarea plăților prin coduri QR
- Suport pentru plăți Request to Pay (RTP)
- Actualizare automată a statutului comenzilor
- Procesare securizată a plăților cu verificare de semnătură
- Suport multilingv (RO, RU, EN)
- Integrare ușoară cu OpenCart

## Cerințe

- Înregistrare pe platforma MIA POS
- OpenCart versiunea 3.x
- PHP 7.2 sau o versiune mai nouă
- Certificat SSL instalat
- Extensiile PHP: _curl_ și _json_ trebuie să fie activate

## Instalare

1. Descărcați fișierul extensiei: **mia-pay-gateway.ocmod.zip**.
2. În panoul de administrare OpenCart, accesați **Extensii > Instalator**.
3. Faceți clic pe **Încărcați** și selectați fișierul extensiei. După încărcare, OpenCart va începe procesul de instalare.
4. Mergeți la **Extensii > Modificări** și faceți clic pe butonul **Actualizare**.
5. Navigați la **Extensii > Extensii** și selectați tipul **Plăți**. Veți vedea **MIA POS Payment Gateway** în listă.
6. Faceți clic pe **Instalare**.
7. Faceți clic pe **Editați** pentru a configura setările necesare.

## Configurare

### Parametri necesari

- **Merchant ID**: Identificatorul unic al comerciantului (oferit de MIA POS).
- **Secret Key**: Cheia secretă pentru autentificarea API (oferită de MIA POS).
- **Terminal ID**: Identificatorul terminalului dvs. (oferit de MIA POS).
- **API Base URL**: URL-ul endpoint-ului API pentru MIA POS. Acest URL trebuie obținut de la banca dvs. Asigurați-vă că testați pluginul mai întâi în mediul de testare al băncii.

### Parametri opționali

- **Redirect Direct**: Când este activat și tipul de plată este QR, utilizatorii mobili sunt redirecționați automat către aplicația bancară la deschiderea paginii de checkout, fără a fi necesară apăsarea manuală a unui buton. Pagina continuă să verifice statusul plății în fundal și redirecționează către URL-ul de succes/eșec la finalizare.

- **Setări status comandă: Plată în așteptare** - Statusul comenzii atunci când plata este în așteptare.
- **Setări status comandă: Plată reușită** - Statusul comenzii după finalizarea cu succes a plății.
- **Setări status comandă: Plată eșuată** - Statusul comenzii când plata eșuează.

## Testare

Pentru testare, trebuie să utilizați mediul de testare al băncii și un cont de test MIA POS. Contactați banca pentru a obține datele de testare.

1. Configurați pluginul folosind datele de testare.
2. Efectuați achiziții de test pentru a verifica procesul de plată.
3. Verificați dacă statusurile comenzilor sunt actualizate corect.
4. Verificați procesarea notificărilor de tip callback.

## Istoricul versiunilor

### 1.0.1

- Comanda este marcată ca achitată doar după ce API-ul MIA POS confirmă plata: terminalul acestui magazin, comanda, suma ei și MDL. Callback-urile cu un câmp pe care MIA POS nu îl semnează, cu o valoare care conține `;` sau fără un câmp obligatoriu sunt refuzate.
- Revenirea cumpărătorului pe pagina de succes sau de eșec poartă un token aleatoriu și modifică comanda doar după răspunsul API-ului.
- O plată confirmată care nu poate fi aplicată (comanda este închisă sau suma diferă) primește o notă pentru personal în istoricul comenzii; statusul comenzii nu se schimbă.
- Înregistrările din istoricul comenzii trimise clientului nu mai conțin datele plății MIA POS; detaliile rămân în note pentru personal.
- Cererile către API expiră după 10 secunde, iar cheia publică MIA POS este păstrată în cache.
- Dacă cumpărătorul a pornit plata de două ori și a achitat codul QR anterior, acea plată achită comanda cât timp comanda încă așteaptă plata.
- O plată confirmată pentru o comandă deja achitată cu altă plată este o posibilă plată dublă: comanda nu se schimbă, personalul primește nota „received but not applied (... possible double payment) - check manually”, iar în log se scrie o eroare.
- Când cumpărătorul revine în timp ce un callback actualizează aceeași comandă, vede mesajul neutru „Plata dvs. este în curs de procesare” în loc de o eroare.
- Orice callback refuzat înainte de verificarea semnăturii primește același răspuns, ca cel care trimite cererea să nu afle ce comenzi și terminale sunt ale acestui magazin.
- Pornirea unei plăți noi blochează comanda și o citește din nou: o comandă achitată sau închisă între timp își păstrează statusul și nu se pornește o plată nouă.
- Refuzurile callback-urilor cu semnătură validă (comandă necunoscută, fără plată MIA POS, altă metodă de plată) și plățile care nu pot fi aplicate se scriu mereu în log ca erori, și cu logarea de depanare oprită.
- Când o plată nu poate fi pornită, cumpărătorul vede un text fix de eroare; detaliile erorii API ajung doar în log.

## Suport

Pentru suport și întrebări, contactați:
- Website: [https://finergy.md/](https://finergy.md/)
- Email: [info@finergy.md](mailto:info@finergy.md)
