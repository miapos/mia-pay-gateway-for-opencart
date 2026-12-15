# MIA POS Payment Gateway pentru OpenCart

Acceptați plăți în magazinul dvs. OpenCart prin sistemul de plăți MIA POS.

Versiunea 1.0.3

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
- În magazin trebuie configurată moneda MDL (codul `MDL`, cu cursul față de moneda implicită a magazinului); cumpărătorul plasează comanda în MDL
- PHP 7.2 sau o versiune mai nouă
- Certificat SSL instalat
- Extensiile PHP: _curl_, _json_ și _openssl_ trebuie să fie activate
- MySQL sau MariaDB. Modulul blochează comanda cu `GET_LOCK` cât timp o modifică. O astfel de blocare ține doar pe un singur server de baze de date: într-un cluster Galera sau alt cluster cu mai multe noduri primare, trimiteți toate conexiunile magazinului la baza de date către un singur nod, altfel două cereri pentru aceeași comandă o pot modifica în același timp.

## Instalare

1. Descărcați fișierul extensiei: **mia-pay-gateway.ocmod.zip**.
2. În panoul de administrare OpenCart, accesați **Extensii > Instalator**.
3. Faceți clic pe **Încărcați** și selectați fișierul extensiei. După încărcare, OpenCart va începe procesul de instalare.
4. Mergeți la **Extensii > Modificări** și faceți clic pe butonul **Actualizare**.
5. Navigați la **Extensii > Extensii** și selectați tipul **Plăți**. Veți vedea **MIA POS Payment Gateway** în listă.
6. Faceți clic pe **Instalare**.
7. Faceți clic pe **Editați** pentru a configura setările necesare.

## Actualizarea de la versiunea 1.0

1. În **Extensii > Instalator**, încărcați noul **mia-pay-gateway.ocmod.zip**. El înlocuiește fișierele modulului și păstrează setările.
2. Nu dezinstalați și nu reinstalați metoda de plată în **Extensii > Extensii**: dezinstalarea îi șterge setările, iar comenzile care așteaptă o plată MIA POS nu pot fi finalizate până nu le introduceți din nou.
3. Comenzile achitate prin MIA POS înainte de actualizare au plata în istoricul comenzii, iar modulul o citește în continuare de acolo.
4. O plată începută pe versiunea 1.0.2 într-un magazin a cărui monedă implicită nu este MDL nu se potrivește ca sumă după actualizarea la 1.0.3, iar comanda nu este marcată ca achitată; comanda primește o notă pentru personal. Verificați manual astfel de comenzi. Dacă plata cumpărătorului a fost primită, decideți manual dacă o atribuiți comenzii sau o returnați cumpărătorului; cereți cumpărătorului să plătească din nou doar dacă plata nu a fost primită. Este mai bine să actualizați când nu există plăți MIA POS începute, dar neachitate.
5. Când moneda implicită este MDL, suma nu se schimbă dacă moneda MDL are două zecimale în magazin (suma se rotunjește după numărul de zecimale al monedei MDL din magazin).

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

### 1.0.3

- Suma plății MIA POS este acum în MDL la cursul salvat în comandă: când moneda implicită a magazinului nu este MDL, totalul comenzii se convertește cu cursul MDL păstrat în comandă, iar aceeași sumă se verifică la confirmarea plății.
- O comandă fără curs MDL (lipsă, zero sau invalid) nu se plătește cu această metodă: plata nu se creează, iar cumpărătorul vede mesajul că moneda nu este acceptată.
- Dacă MDL nu se află în lista de monede a magazinului, plata nu se creează nici ea (ca și fără curs).

### 1.0.2

- Când cumpărătorul pornește din nou plata aceleiași comenzi (apasă de două ori butonul de plată sau plătește dintr-o a doua filă), modulul trimite către MIA POS aceeași cerere, astfel încât, cât timp plata anterioară încă poate fi achitată, cumpărătorul primește acea plată în loc de una nouă. Pentru aceasta este nevoie de un server MIA POS care returnează plata unei cereri repetate; un server fără această regulă creează o plată nouă, ca înainte.
- Linkurile de revenire poartă un singur token pe comandă, calculat din cheia secretă, terminal și comandă. Revenirea verifică ultima plată a comenzii salvată cu acest token; pe pagina de succes, când aceasta nu este achitată, verifică și până la trei plăți anterioare ale comenzii, începând cu cea mai recentă, iar una achitată finalizează comanda la revenire, ca înainte. O plată anterioară achitată achită în continuare comanda și prin callback-ul ei.
- Revenirea pe pagina de succes când plata nu este încă confirmată afișează mesajul „Plata dvs. este în curs de procesare” și nu modifică comanda: o actualizează callback-ul. Revenirea pe pagina de eșec funcționează ca înainte.

### 1.0.1

- Comanda este marcată ca achitată doar după ce API-ul MIA POS confirmă plata: terminalul acestui magazin, comanda, suma ei și MDL. Callback-urile cu un câmp pe care MIA POS nu îl semnează, cu o valoare care conține `;` sau fără un câmp obligatoriu sunt refuzate.
- Revenirea cumpărătorului pe pagina de succes sau de eșec poartă un token aleatoriu și modifică comanda doar după răspunsul API-ului.
- Un link de revenire al cărui token nu corespunde niciunei plăți a comenzii (token greșit, lipsă sau care nu poate fi citit) afișează mesajul neutru „Plata dvs. este în curs de procesare” în loc de „Sesiune invalidă... Încercați din nou”, ca un cumpărător care a plătit să nu plătească din nou. Comanda este actualizată de callback.
- O plată confirmată care nu poate fi aplicată (comanda este închisă sau suma diferă) primește o notă pentru personal în istoricul comenzii; statusul comenzii nu se schimbă.
- Înregistrările din istoricul comenzii trimise clientului nu mai conțin datele plății MIA POS; detaliile rămân în note pentru personal.
- Cererile către API expiră după 10 secunde, iar cheia publică MIA POS este păstrată în cache.
- Dacă cumpărătorul a pornit plata de două ori și a achitat codul QR anterior, acea plată achită comanda cât timp comanda încă așteaptă plata.
- O plată confirmată pentru o comandă deja achitată cu altă plată este o posibilă plată dublă: comanda nu se schimbă, personalul primește nota „received but not applied (... possible double payment) - check manually”, iar în log se scrie o eroare.
- Când cumpărătorul revine în timp ce un callback actualizează aceeași comandă, vede mesajul neutru „Plata dvs. este în curs de procesare” în loc de o eroare.
- Orice callback refuzat înainte de verificarea semnăturii primește același răspuns.
- Pornirea unei plăți noi blochează comanda și o citește din nou: o comandă achitată sau închisă între timp își păstrează statusul și nu se pornește o plată nouă.
- Refuzurile callback-urilor cu semnătură validă (comandă necunoscută, fără plată MIA POS, altă metodă de plată) și plățile care nu pot fi aplicate se scriu mereu în log ca erori, și cu logarea de depanare oprită.
- Când o plată nu poate fi pornită, cumpărătorul vede un text fix de eroare; detaliile erorii API ajung doar în log.
- O eroare la revenirea cumpărătorului pe pagina de succes sau de eșec (a bazei de date, a unui e-mail sau PHP) ajunge doar în log. Cumpărătorul vede pagina de succes când comanda este achitată, iar altfel, și când baza de date cade în timp ce se verifică linkul de revenire sau comanda, mesajul neutru „Plata dvs. este în curs de procesare”, nu o eroare, ca un cumpărător care a plătit să nu plătească din nou. Același mesaj apare și când API-ul MIA POS nu poate fi întrebat despre plată la revenire (nu poate fi accesat sau răspunde cu o eroare) sau arată plata ca reușită, dar comanda nu a putut fi finalizată cu ea (de exemplu, statusul ei nu a putut fi schimbat). Comanda este apoi finalizată de callback: MIA POS îl retrimite timp de aproximativ două zile. O plată reușită care nu corespunde comenzii (altă sumă, alt terminal sau altă comandă) afișează în schimb eroarea de verificare, pentru că nici callback-ul nu o acceptă: magazinul trebuie să verifice acea plată, pe care logul o indică indiferent de setarea debug.
- Un callback de succes este decis sub blocarea comenzii, după comanda așa cum este în acel moment. Nota pentru personal cu plata care achită comanda se scrie în aceeași înregistrare din istoricul comenzii ca statusul de achitare, iar clientul este notificat după ea, astfel o a doua plată a aceleiași comenzi este recunoscută mereu, chiar și cât timp prima se aplică încă.
- O plată confirmată pentru o comandă deja achitată fără o plată MIA POS în istoric (marcată achitată manual sau prin altă metodă de plată) primește și ea nota pentru personal și o eroare în log: o posibilă plată dublă.
- Modulul citește înregistrările plăților doar din intrările de istoric pe care le scrie el însuși (note pentru personal, netrimise clientului), nu din alte comentarii.
- Când istoricul comenzii numește mai multe plăți MIA POS ca plăți care au achitat comanda (o schimbare de status care nu s-a păstrat, apoi o plată ulterioară), ultima este plata care a achitat comanda: un callback repetat al unei plăți anterioare primește nota pentru personal a unei plăți pentru o comandă deja achitată cu altă plată.
- Un callback repetat cu același rezultat eșuat, expirat sau în așteptare, sau o reîncărcare a paginii de eșec, nu adaugă a doua intrare în istoric și nu trimite clientului al doilea e-mail.
- O plată poate fi pornită doar pentru o comandă plasată cu această metodă de plată. Când comanda este actualizată chiar în acel moment, cumpărătorul este rugat să încerce din nou peste un minut. Cumpărătorul vede doar textele modulului, niciodată detalii ale erorilor de bază de date sau de e-mail.
- După o obținere eșuată a cheii publice MIA POS, cheia nu este cerută din nou timp de 60 de secunde.
- Callback-urile pe care MIA POS le va retrimite (HTTP 503: API-ul nu poate fi accesat, plata nu este încă finalizată, semnătura nu poate fi verificată), erorile de procesare și callback-urile primite cât timp modulul nu este configurat (fără setările API) se scriu în log ca erori, și cu logarea de depanare oprită.

## Suport

Pentru suport și întrebări, contactați:
- Website: [https://finergy.md/](https://finergy.md/)
- Email: [info@finergy.md](mailto:info@finergy.md)
