# Project Dashboard Agent

Linux paskyrų agentas vykdo projektų diegimo ir ataskaitų užduotis. Pradinė versija paimta iš project-dashboard (ba30104). Projekto reporteris ir priklausomybių atnaujinimo agentas yra atskiri komponentai.

Nuo 1.1.0 agentas gali diegti projektą be „ProjectBuilder“, kai neatnaujinamos priklausomybės. Automatiškai patvirtintą diegimą jis tęsia iškart, pakartotinai patikrinęs reviziją ir vietinius failus. Vykstant darbams agentas apklausia skydelį kas sekundę, ramybės metu intervalas ilgėja iki 4 sekundžių.

## Įdiegimas

Administratoriaus teisėmis klonuokite repozitoriją. Konfigūraciją ir privačius raktus laikykite už jos ribų.

```sh
git clone https://github.com/uniquexor/project-dashboard-agent.git /opt/project-dashboard-agent
install -d -m755 /opt/project-dashboard
ln -s /opt/project-dashboard-agent/bin/agent /opt/project-dashboard/agent
```

Naujai tarnybai naudokite [systemd šabloną](bin/agent/project-dashboard@.service). Patikrinkite PHP kelią. Senesniuose serveriuose /opt/project-dashboard/agent gali būti simbolinė nuoroda į /opt/project-dashboard-agent/bin/agent. PHP tada naudoja ir tos pačios repozitorijos bin/report-worker.php.

## Atnaujinimas

1.0.0 versija praneša protokolą ir galimybes. Jei serveryje įdiegtas „Server Updater“ 1.0.0 arba naujesnis, po pradinio paskyrų susiejimo vieną kartą kaip root vykdykite `bash /opt/project-dashboard-server-updater/manage.sh agent`. Toliau naudokite skydelio „Komponentai, eiga ir istorija“. Valdomos versijos naudoja `/opt/project-dashboard-releases/agent/current`. Ankstesnė kopija lieka atkūrimui.

### Rankinis atnaujinimas tik nevaldomoms kopijoms

Kai paskyra nevykdo užduočių, atnaujinkite kodą ir perkraukite jos tarnybą. Vietoje demo nurodykite paskyros vardą. Jei paskyrų kelios, perkraukite kiekvieną tarp užduočių.

```sh
cd /opt/project-dashboard-agent
git pull --ff-only
php tests/site-workflow.php
systemctl restart project-dashboard@demo
systemctl is-active project-dashboard@demo
```

## Rankinis paketų talpyklų valymas

Tik skydelyje pažymėjus paketų talpyklų valymą, vykdytojas po diegimo veiksmų prieš ataskaitą vykdo `npm cache clean --force` ir `composer clear-cache` paskyros standartinėse talpyklose `~/.npm` ir `~/.cache/composer`. Reikia abiejų leidimų `npm` ir `composer`. Talpyklos bendros paskyros projektams. Šio veiksmo negalima įjungti per `agent-workflows.json`. Jis nekeičia `node_modules`, `vendor`, Yii talpyklos ar `www/assets`.

## Paskyros konfigūracija

Naudokite Linux, PHP CLI su curl, proc_open, GNU timeout, Git arba SVN. Kiekvienai ne root paskyrai skirkite atskirą konfigūraciją už viešo katalogo ribų (root ir paskyros grupė, 0640) bei privatų raktų katalogą (paskyros savininkas, 0700). Kiekvienos paskyros token sugeneruokite su `openssl rand -hex 32`. Nenaudokite reporterio rakto.

```json
{
    "dashboard": "https://dashboard.example",
    "username": "demo",
    "token": "<64 hex>",
    "root": "/home/demo",
    "keys": "/var/lib/project-dashboard/demo",
    "workflows": ["deploy", "update", "combined"],
    "allow": ["checkout", "composer", "npm", "report"],
    "projects": {
        "23": { "params": true, "allow": ["checkout", "composer", "npm", "build", "migrations", "report"], "defaults": { "build": true } }
    }
}
```

Paskyros teisėmis vykdykite `php /opt/project-dashboard-agent/bin/agent/account.php /etc/project-dashboard/demo.json pair`. Serverio kortelėje pridėkite OS paskyrą su tuo pačiu vardu, baziniu katalogu ir gautu SHA-256. Paleiskite `project-dashboard@demo.service` naudodami pateiktą šabloną arba per cron be argumento serve kartą per minutę. Viena tarnyba aptarnauja visus paskyros projektus, o pcntl leidžia atskirai atlikti ilgesnius darbus.

Projekto kelias turi būti tikras katalogas nurodytoje srityje, su yii, vendor ir veikiančiu reporter/send. Tikrinamas reporterio projekto ID. Yii config/params.php naudokite params. Numatytoji saugykla ir šaka nustatomos pagal vietinę Git arba SVN kopiją. Galima fiksuoti repo ir branch projekto nustatymuose serveryje. GitHub skaitymo raktas sukuriamas paskyros kataloge. Esamam raktui įrašykite identity (kelias, šalia turi būti .pub) arba existingAccess (naudoti dabartinę prieigą). Iš anksto patikrinkite GitHub SSH serverio raktą ir įrašykite į known_hosts arba nurodykite knownHosts kelią.

### Projekto diegimo teisės Linux serveryje

Administratoriui skirta komanda naudoja Python 3.6+, runuser ir Linux acl įrankius. Failas ir jo kelio katalogai turi priklausyti root ir būti apsaugoti nuo kitų naudotojų rašymo. Vykdytojui sudo teisių nereikia.

Pridėję projektą, skiltyje „Diegimas → Diegimo teisės (ACL)“ nukopijuokite komandą. Patikrinkite vietinę OS paskyrą ir absoliutų projekto kelią. Vykdykite kaip root tik tada, kai projektas nediegiamas ir jo failai nekeičiami. Projekto katalogas turi priklausyti šiai paskyrai. Pavyzdys

```sh
python3 -I /opt/project-dashboard-agent/bin/agent/permissions.py demo '/home/demo/web'
```

Prieš kiekvieną pakeitimų grupę ankstesnės teisės įrašomos į komandos nurodyto katalogo before.acl failą. Jei komanda sustoja, ankstesnės grupės gali būti pakeistos. Atkurdami peržiūrėkite kopiją ir patikrinkite, ar keliai tebėra tie patys. Atkūrimas vykdomas per setfacl -P --restore su patikrinta kopija.

Prieigos teisės taikomos lock failams, vendor, node_modules, assets/vue/dist, www/vue/dist, Git sekamų failų tėviniams katalogams ir Git darbiniams metaduomenims. Skriptas neseka simbolinių nuorodų ir nekeičia kelių kietųjų nuorodų turinčių failų ar .env failų. Git hooks praleidžiami.

Prieš paleisdami patikrinkite projekto šakninio katalogo grupę ir PHP proceso narystę joje. Kai ši grupė turi skaitymo ir perėjimo teises, jos ID skiriasi nuo nulio ir savininko pagrindinės grupės ID, skriptas ją naudoja kaip bendrą skaitymo grupę. Kitu atveju atliekamas tik diegimo paskyros ACL paruošimas ir grupės patikra praleidžiama.

Bendrai grupei skriptas paruošia vendor, assets/vue/dist ir www/vue/dist. Jei yra tėvinis katalogas, trūkstamą išvesties katalogą sukuria projekto savininko teisėmis. Esamiems failams nustato grupės skaitymą, katalogams papildomai suteikia perėjimo teisę, setgid ir paveldimas ACL. Atskiras paveldimas grupės ACL įrašas išlaiko skaitymo prieigą ir tada, kai katalogas praranda setgid. Anksčiau paruoštiems projektams komandą pakartokite, jei tokio įrašo nėra. Atkūrus before.acl naujai sukurti katalogai lieka.

Po Git fast-forward ir vietinių lock failų atkūrimo vykdytojas paleidžia permissions.py su --git projekto paskyros teisėmis. Jei aptikta bendra projekto grupė, tikrinami tik pakeisti arba nauji programos failai, jų katalogai ir atkurti lock failai. Kai prieigos trūksta, vykdytojas suteikia grupei skaitymą, katalogams ir perėjimą. Svetimai failo grupei teisių neprideda. Paslėpti keliai, privatūs katalogai, simbolinės nuorodos ir į leidžiamų tipų sąrašą nepatenkantys failai praleidžiami. Sąrašą apibrėžia application_file. Paslapčių nelaikykite sekamuose programos failuose. Aptikus konfliktuojančią ACL kaukę diegimas sustoja, Git pakeitimai lieka. Atnaujinkite SiteWorkflow.php ir permissions.py kartu.

Rengdamas planą ir prieš keisdamas reviziją vykdytojas paleidžia permissions.py --preflight suplanuotiems Composer ir build žingsniams. Aptikęs bendrą projekto grupę tikrina vendor ir esamų Vue dist katalogų skaitymą ir paveldėjimą. Failų medžio neperžiūri. Jei nėra nė vieno dist, tikrina žinomus išvesties kelius su esamu tėviniu katalogu. Jei grupės neaptinka, grupės patikrą praleidžia. Atnaujinkite SiteWorkflow.php, SiteClient.php ir permissions.py kartu.

Vykdytojas matuoja laiką tarp žingsnių pradžios pranešimų, įskaitant ryšio laiką. Autonominio diegimo žurnalas išsaugo ir trukmes. Ataskaitos laikas skaičiuojamas nuo diegimo patvirtinimo iki galutinės būsenos užregistravimo valdymo skydelyje.

Kai išvesties katalogas paveldi bendrą projekto grupę ir turi grupės skaitymo bei perėjimo teises, vykdytojas Composer ir build žingsniams laikinai taiko umask 0027. Po šių žingsnių jis paleidžia permissions.py su `--check composer` arba `--check build` projekto paskyros teisėmis. Patikra vertina grupės prieigą pagal ACL ir kaukę. Ji nekeičia teisių ir netikrina PHP proceso narystės grupėje. Nepavykus patikrai diegimas sustoja, jau atlikti pakeitimai lieka. Patikrinkite teises ir prireikus pakartokite ACL paruošimą.

### Ataskaitos

Dashboard’as užsako naktines ataskaitas 03–04 val. savo laiku ir po priklausomybių diegimo. Patikrinę ryšį pašalinkite tik atitinkamus ankstesnius reporter/send cron įrašus ir išjunkite pavienes dashboard-site bei dashboard-refresh tarnybas. Vietinės reporterio eilės vykdytojas, jei naudojamas, turi likti. Registrų patikrai palikite inventory/check. Serverio inventorius siunčiamas atskirai kartą per serverį.

### Projekto diegimo nustatymai

Tikslinėje revizijoje projekto šaknyje galima laikyti `agent-workflows.json`. Jis visiškai pakeičia serverio projekto `defaults`. Visi laukai neprivalomi. Pavyzdys

```json
{
    "build": { "onChange": ["assets/vue/**", "vite.config.js", "package.json", "package-lock.json"] },
    "migrations": true,
    "cache": { "auto": false },
    "services": [
        { "name": "example-queue.service", "label": "Užduočių eilė", "onChange": ["**/*.php", "composer.lock"] },
        { "name": "example-worker.service" }
    ]
}
```

`true` įtraukia žingsnį į kiekvieną jam tinkamą planą, `false` jį išjungia. Su `{"auto":false}` žingsnį galima pasirinkti tik rankiniu būdu. `onChange` tikrina bent vieną santykinį Git arba SVN kelią, įskaitant ištrintus failus, planuojamus ir atkuriamus lock failus. `*` ir `?` veikia viename kelio komponente, atskiras `**` atitinka nulį arba daugiau katalogų. Iki 64 šablonų vienam veiksmui. Jei migracijos gali ateiti iš paketų, atsižvelkite ir į jų lock failus arba palikite `true`.

Galima nurodyti iki 16 konkrečių .service vardų. Be `onChange` servisas perkraunamas pasikeitus failams arba diegiant paketus. Vien priklausomybių atnaujinimas be projekto diegimo servisų neperkrauna. Žingsnių eilė yra revizija, būtini paketai, build, migracijos, Yii talpykla, servisai deklaravimo tvarka, versijų ataskaita. Automatiškai ataskaita siunčiama įdiegus paketus. Paskyros agentas su būsenos pranešimu pateikia įdiegtos versijos veiksmų sąrašą. Pavienėms ir grupinėms užduotims suvestinė įsimena pasirinkimus paleidimo metu ir pritaiko juos pagal tikslinės revizijos leidžiamus veiksmus. Jei pasirinkto serviso nebėra, užduotis sustoja prieš įrašant paketų pakeitimus. Papildomo patvirtinimo nereikia. Neužbaigtus sąlyginius veiksmus agentas vėl pasiūlo kitame plane. Rankiniu būdu išjungtą automatiką reikia pakartoti rankiniu būdu.

#### Vienkartinis servisų perkrovimo įjungimas serveryje

Pirmiausia atnaujinkite suvestinę ir paskyrų agentus per Git, kol nevyksta užduotys. Vykdytojo kodas, kelio katalogai ir systemd failai turi priklausyti root ir būti apsaugoti nuo kitų naudotojų rašymo. Naudokite atskirą `/opt/project-dashboard-agent` saugyklą. Administratoriaus komandos po `git pull --ff-only`

```sh
cd /opt/project-dashboard-agent
install -m 0644 bin/agent/project-dashboard-restart.socket bin/agent/project-dashboard-restart@.service /etc/systemd/system/
systemctl daemon-reload
systemctl enable --now project-dashboard-restart.socket
systemctl restart project-dashboard@demo
```

Vietoje demo nurodykite paskyrą. Atnaujinę agentą perkraukite kiekvieną jo paskyrą. Jei servisų perkrovimo nereikia, lizdo diegti nereikia. Jį išjungia `systemctl disable --now project-dashboard-restart.socket`. Vykdytojui palikite `NoNewPrivileges=yes`.

Lizdas priima vietines užklausas. Pagal Linux SO_PEERCRED nustatoma paskyra ir skaitomas jos root valdomas `/etc/project-dashboard/<paskyra>.json`. Prieš keičiant serverio reviziją tikrinami visi pasirinkti servisai. Prieš kiekvieną perkrovimą pagalbinė programa per HTTPS vieną kartą gauna leidimą konkrečiam vykdomam patvirtinto plano žingsniui. Tikrinami projekto ID, serveris, paskyra, kelias, užduotis ir serviso vardas. Net autonominiam diegimui šiuo metu būtinas ryšys su suvestine. Nepavykus patikrai diegimas sustoja. Anksčiau įrašyti pakeitimai lieka.

Leidžiamas tik tiksliai sutampantis `WorkingDirectory`, priklausantis vykdytojo paskyrai, ir `User` lygus tai paskyrai arba www-data. Serviso failas turi būti `/etc/systemd/system/<vardas>.service`, įkeltas be papildomų drop-in failų, nuorodų, RootDirectory ar RootImage. Root servisai, alias ir šablonai neleidžiami. Po restart tikrinama is-active būsena. Projektui skirkite atskirą katalogą. Viena Linux paskyra nesukuria saugumo izoliacijos tarp jos vykdomų projektų. Administratoriui lieka atsakomybė patikrinti paties systemd vieneto privilegijas ir priklausomybes.

#### Numatytieji veiksmai ir patikros

Diegiant su priklausomybių atnaujinimu arba be jo, migracijos pagal nutylėjimą vykdomos, jei projekto `allow` sąraše yra `migrations`. Atskiro failo tam nereikia. Jei leidimo nėra, agentas praleidžia migracijas, o aiškiai nurodžius `"migrations": true` atmeta planą.

Norėdami išjungti migracijas, įrašykite `{"migrations":false}` į `agent-workflows.json` arba, jei failo nėra, nustatykite `defaults.migrations` į `false`. Talpyklos išvalymas (`cache`) pagal nutylėjimą išjungtas.

Prieš patvirtinimą ir diegimą Git vykdytojas tikrina vietinius pakeitimus tiek indekse, tiek darbiniame kataloge. Nesusiję pakeitimai lieka vietoje. Diegimą stabdo konfliktai su diegiama revizija, neišspręsti sujungimai, pakeistas sekamas agent-workflows.json ir suplanuotų veiksmų manifestų bei kitų saugomų kelių pakeitimai. Vykdytojas naudoja tik fast-forward ir nedaro automatinio stash. Klaidoje rodomi santykiniai failų keliai. Pasirinktiniai build skriptai gali naudoti ir kitus vietinius failus, todėl peržiūrėkite jų poveikį. SVN patikra išlieka griežta.

Vykdytojas lygina darbinės kopijos ir tikslinę Git arba SVN revizijas. Composer diegimą lemia composer.json ir composer.lock, npm diegimą – package.json, package-lock.json, npm-shrinkwrap.json ir .npmrc projekto šaknyje. Vykdytojas taip pat įtraukia suplanuotus ir atkuriamus lock failus. Jei nėra vendor/composer/installed.json arba node_modules, diegiamos atitinkamos priklausomybės. Kad po nepavykusio diegimo būtų galima pakartoti tik nebaigtus žingsnius, prieš revizijos keitimą vykdytojas privačiame projekto kopijų kataloge sukuria pending-composer arba pending-npm katalogus. Po kiekvieno sėkmingo žingsnio jo žymą pašalina.

Jei build taisyklė nenurodyta, visuose trijuose scenarijuose net ir praleidus npm ci automatiškai vykdomas npm run build, jei diegiamos revizijos package.json turi netuščią scripts.build. Norėdami praleisti šį žingsnį, agent-workflows.json nurodykite `{"build":false}`. Jei build aiškiai įjungtas, o skripto nėra, planas atmetamas. Kai build reikalingas, vietiniame projekto allow sąraše turi būti build. Be šio leidimo vykdytojas sustoja prieš keisdamas reviziją.

Vykdytojas tikrina vietinius leidimus prieš patvirtinimą ir prieš diegimą. Automatiškai nustatomi Composer ir npm pagal sekamus manifestus ir lock failus. Diegiama su išjungtais Composer papildiniais bei skriptais ir npm install skriptais. Build vykdo npm run build, migrations vykdo Yii migrate be interaktyvaus patvirtinimo, cache vykdo Yii cache/flush-all. Paprastas atnaujinimas praleidžia migracijas. Nežinomi laukai ir komandų eilutės atmetami. Build ir Yii gali vykdyti repozitorijos kodą, todėl tvirtinkite tik patikimas revizijas. Neduokite svetainei root ar Docker prieigos.

### Autonominis diegimas

Vykdytojui reikia privataus rašomo katalogo už projekto ribų. Kol diegimo eiga nepatvirtinta, pranešimai saugomi `$HOME/.project-dashboard-progress/`. Paskyros vykdytojas juos pakartotinai siunčia prisijungęs prie API, atskiras `site.php` vykdytojas tai daro per kitą paleidimą. Saugomi pranešimai apie žingsnius ir galutinį rezultatą. Diegimo komandų iš šių failų vykdytojas nekartoja. Po dviejų valandų be eigos patvirtinimo užduotis pažymima kaip neaiškios būsenos ir reikia rankinės patikros.

Prieš pirmą diegimą patikrinkite ir esamus projektus, kurių `allow` sąraše jau yra `migrations`. Jiems migracijos dabar įjungtos pagal nutylėjimą.

### Vietinių lock failų atkūrimas

Patikrinkite, ar vykdytojo `HOME` yra rašomas ir už viešo projekto katalogo ribų.

Kai serverio parinktis įjungta, per patikrą vykdytojas apskaičiuoja pakeistų failų SHA-256 ir perduoda planui. Prieš Git sujungimą jis išsaugo kopijas ir atkuria tik atitinkamam diegimo žingsniui reikalingus `composer.lock` ir `package-lock.json` iš dabartinės serverio revizijos. Ištrinti, į indeksą įtraukti ar po patikros pasikeitę failai sustabdo diegimą. Jei nepavyksta išsaugoti kopijų, failai neatkuriami. Po sujungimo vykdomi suplanuoti `composer install` ir `npm ci`, net kai revizija nepasikeitė.

Kopijų katalogas yra `$HOME/.project-dashboard-locks/<SHA-256>`. Jo pavadinimą projekto šaknyje parodo `printf %s "$(pwd -P)" | sha256sum`. Kiekvienam failui paliekamos penkios naujausios kopijos su UTC data ir pradine Git revizija. Eigos lange rodoma, kuriuos failus numatyta atkurti ir ar vykdytojas patvirtino atkūrimą.

Diegiama esamoje darbinėje kopijoje. Prieš migracijas pasirūpinkite atsargine kopija. Jei žingsnis nepavyksta, vykdymas sustoja, automatinio ankstesnės būsenos atkūrimo nėra. Po neaiškaus rezultato patikrinkite serverį ir repozitoriją. Po sėkmingo diegimo „Dashboard“ užsako reporter/send ir registrų patikrą tik jei vykdytas composer install arba npm ci. Kitais atvejais užduotis baigiama iškart. Rankinės ir naktinės ataskaitos nesikeičia.
