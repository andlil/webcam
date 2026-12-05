# Kameravisare

Enkel webbapp i PHP som visar flera webbkameror i ett rutnät. Gjord för iPhone/iPad
som hemskärmsapp, körs i Docker bakom Traefik.

- **Snapshot-kameror** (JPG-URL) laddas om med eget intervall per kamera
- **MJPEG-strömmar** (`multipart/x-mixed-replace`) visas live
- **H.264/H.265 via RTSP** spelas som video (HLS) via [go2rtc](https://github.com/AlexxIT/go2rtc), med några sekunders fördröjning
- Rutnätet anpassar sig efter antal kameror (1, 2×2, 3×3 …)
- Tryck på en ruta = helskärm, tryck igen = tillbaka. Svep vänster/höger i helskärm för att byta kamera
- Basic auth (och digest) i URL:en eller som egna fält
- Tydlig röd markering med tid för senaste bild när en kamera inte svarar, gul när den hackar
- Allt stängs ner när appen inte syns och kopplas upp igen när du öppnar den
- Dra nedåt för att ladda om (hemskärmsappar på iOS saknar annars omladdning)

## Så fungerar det

Webbläsaren pratar aldrig direkt med kamerorna. `cam.php` hämtar bilden/strömmen
och skickar den vidare. Det gör att

- lösenord och kamerornas interna adresser aldrig når webbläsaren
- basic auth fungerar (Safari blockerar `user:pass@` i bild-URL:er)
- du slipper blandat innehåll (HTTPS-sida, HTTP-kameror) och CORS-problem
- proxyn bara kan nå kameror som står i konfigurationen

För MJPEG skriver proxyn ett hjärtslag per bildruta. Sidan frågar `status.php`
var tredje sekund och kopplar upp strömmen igen om den har frusit, utan
extra anslutningar mot kameran.

För H.264 (`type = h264`) går vägen via go2rtc, som körs i en egen container
utan kontakt utåt:

```
kamera --RTSP--> go2rtc --HLS--> cam.php --HTTPS--> webbläsaren
```

camview lägger upp kamerorna i go2rtc automatiskt utifrån `cameras.ini`. go2rtc
packar om videon utan att koda om den, och kopplar bara upp sig mot kameran när
någon tittar. Videon spelas i Safari med inbyggd HLS, i andra webbläsare med
hls.js. Står videon still i mer än 12 sekunder kopplas den upp igen.

## Kom igång

```bash
cp config/cameras.ini.example config/cameras.ini
```

Redigera `config/cameras.ini` (se kommentarerna i filen). Traefik-inställningarna
ligger i en egen fil som Docker Compose läser in automatiskt:

```bash
cp docker-compose.override.example.yml docker-compose.override.yml
```

Ändra `Host(...)` i `docker-compose.override.yml`. Både den och `cameras.ini` är
git-ignorerade, så dina ändringar krockar aldrig med en `git pull`. Starta sedan:

```bash
docker compose up -d --build
```

Konfigurationen läses om vid varje sidladdning. Ingen omstart behövs när du ändrar kameror.

### Konfiguration i korthet

```ini
title  = Kameror
layout = grid        ; grid (1, 2x2, 3x3 …) eller auto (bästa yta för skärmens form)

[uppfart]
name     = Uppfart
url      = http://admin:hemligt@192.168.1.50/snapshot.jpg
type     = snapshot
interval = 2

[entre]
name = Entré
url  = http://user:pass@192.168.1.52/video.mjpg
type = mjpeg
grid = snapshot      ; valfritt: stillbilder i rutnätet, live först i helskärm

[axis]
name         = Axis
url          = rtsp://viewer:hemligt@192.168.1.60/axis-media/media.amp?videocodec=h264&resolution=1280x720
snapshot_url = http://192.168.1.60/axis-cgi/jpg/image.cgi?resolution=640x360
auth         = digest
type         = h264
```

Specialtecken i lösenord i URL:en måste URL-kodas (`@` → `%40`, `:` → `%3A`).
Alternativt använder du `username =` och `password = "…"` som egna rader.
Många kameror (Hikvision, Dahua, Axis) kräver digest och då anger du `auth = digest`.

### H.264-kameror

- I rutnätet visas **stillbilder** (`grid = snapshot` är standard för h264), i
  helskärm **video**. Nio videoströmmar samtidigt är tungt för en telefon. Vill
  du ändå ha video i rutnätet: `grid = live`.
- Ange gärna **`snapshot_url`** – kamerans egen JPG-adress. Utan den plockar
  go2rtc ut en bild ur videon, vilket kräver en ny RTSP-anslutning för varje bild.
- **Fördröjning:** cirka 1–3 sekunder.
- **H.265** fungerar på enheter som kan avkoda det (moderna iPhone/iPad/Mac),
  men inte i alla datorwebbläsare. Har kameran en H.264-ström är den säkrare.
- **iOS i strömsparläge** startar inte video automatiskt. Rutan visar då
  "Tryck för att spela".
- **Axis M2014-E:** RTSP på `/axis-media/media.amp` (max 1280×720), stillbild på
  `/axis-cgi/jpg/image.cgi`. Axis använder digest för HTTP, därav `auth = digest`.

## iPhone/iPad som hemskärmsapp

Öppna sidan i Safari, välj **Dela → Lägg till på hemskärmen**. Appen startar då
i helskärm utan Safaris adressfält, med svart statusrad.

Om appen skulle hänga sig: dra nedåt var som helst på skärmen tills
pilen blir grön och släpp, så laddas sidan om.

Tips: med många MJPEG-kameror på telefonen kan `grid = snapshot` spara batteri
och data. Du får fortfarande live när du trycker upp en kamera i helskärm.

`layout = auto` ger bättre utnyttjande på en iPhone i stående läge: 4 kameror
blir då 1×4 i stående läge och 2×2 i liggande, i stället för 2×2 som alltid.

## Traefik

- **Använd HTTPS (HTTP/2).** Webbläsare tillåter bara cirka 6 samtidiga
  anslutningar per värd över HTTP/1.1. Varje MJPEG-ström håller en anslutning
  öppen, så över vanlig HTTP fastnar ström nummer 7 och uppåt. Med TLS via
  Traefik får du HTTP/2 och det problemet försvinner.
- **Lägg inte på `compress`-middleware** och inte heller `buffering` på den här
  routern. Båda kan hålla tillbaka MJPEG-strömmen.
- **Skydda sidan.** Override-filen har en `ipallowlist` som bara släpper in
  privata nät (LAN/VPN). Det fungerar smidigast med hemskärmsappar. Basic auth på
  Traefik fungerar också, men iOS-appar i fristående läge frågar ofta om
  lösenordet igen. Authelia/Authentik via forward-auth är ett alternativ om du
  behöver nå sidan utifrån.

Bara camview kopplas till Traefik-nätet. go2rtc ligger på ett internt nät
som bara camview når, och dess API exponeras aldrig.

## Kapacitet

Varje öppen MJPEG-ström håller en Apache-process (cirka 10–15 MB). Standardgränsen
är 150 samtidiga. Det räcker gott för några kameror och några enheter. Kamerorna
själva tål ofta bara ett fåtal samtidiga strömmar. Varje enhet som tittar öppnar
en egen ström, så använd `grid = snapshot` om kameran börjar neka anslutningar.

H.264-video går via go2rtc, som delar en anslutning mot kameran mellan alla som
tittar. Videosegmenten hämtas i korta anrop och håller inga Apache-processer
öppna.

## Filer

```
app/lib/config.php      läser och validerar cameras.ini
app/lib/camera.php      curl mot kamerorna, snapshot, MJPEG-proxy, bildruta ur MJPEG
app/lib/go2rtc.php      H.264 via go2rtc: lägger upp strömmar, HLS-proxy, bild ur video
app/public/index.php    sidan (skickar bara namn/typ/intervall till webbläsaren)
app/public/cam.php      proxy: ?id=…  [&mode=stream|frame|hls]
app/public/status.php   hälsostatus för MJPEG-strömmar
app/public/app.js       rutnät, uppdatering, helskärm, felhantering
app/public/ptr.js       dra nedåt för att ladda om
app/public/img/         icon.svg är originalet, PNG-filerna och favicon.ico är framtagna ur den
app/public/vendor/      hls.js (för webbläsare utan inbyggd HLS)
config/                 cameras.ini (monteras read-only i containern)
go2rtc/go2rtc.yaml      go2rtc:s inställningar (kamerorna läggs inte in här)
docker-compose.override.example.yml   Traefik-inställningar, kopieras till docker-compose.override.yml
```

## Felsökning

Testa en kamera direkt genom proxyn:

```bash
curl -i "https://kameror.example.lan/cam.php?id=uppfart"
```

Ett fel ger HTTP 502 med orsaken i klartext, t.ex. `Kameran svarade med HTTP 401`
(fel lösenord eller fel `auth`) eller `Kameran skickade ingen MJPEG-ström` (fel `type`).

För H.264-kameror finns två adresser att testa:

```bash
curl -i "https://kameror.example.lan/cam.php?id=axis&mode=frame"
```

```bash
curl -i "https://kameror.example.lan/cam.php?id=axis&mode=hls"
```

Den första ska ge en JPG och den andra en spellista som börjar med `#EXTM3U`.
`Kameran svarar inte (ingen video …)` betyder att go2rtc inte når kameran: kolla
RTSP-adressen och inloggningen. go2rtc:s logg visar orsaken:

```bash
docker logs camview-go2rtc
```
