# De uitkomst van een pagina cachen

`2026-12-01` · Mitchell Holzmann · aanleiding: review op norday-agency/api-gateway-drupal#22

## Waarom

- De gateway cachet bij een content-response het Resource-object, niet wat er naar de frontend gaat.
- `toArray()` draait daardoor bij elke request opnieuw, met alle lookups die een resource doet: vertalingen, gerelateerde lijsten, zoekopdrachten.
- Bij KNAW kostte elke detailpagina zo minstens één Drupal-call (`DataService::getTranslation()` heeft geen cache), ook als de content zelf uit de cache kwam. Dat woog mee bij de storingen van knaw.nl op 12 en 16 november.
- Eén lookup cachen lost één geval op. De uitkomst cachen lost ze allemaal op.

## Scope

- **Wel:** `DataService::getContentTypeJson()` (lijst en detail) cachet de gerenderde uitkomst als array.
- **Wel:** `CacheContent` onthoudt van welke tags een gecachte waarde via geneste lookups afhangt, en of zo'n lookup mislukte.
- **Niet:** `getContentType()` en `getContentTypeByQuery()`. Die geven resources terug aan projectcode.
- **Niet:** de preview-endpoint (niet gecachet), menu's en settings (waren al arrays).
- **Niet:** tijdsafhankelijke logica in resources. Zie Risico's.

## Acceptatiecriteria

1. De response van lijst en detail is byte voor byte gelijk aan die van `main`.
2. Een tweede request naar dezelfde URL doet geen enkele Drupal-call, ook niet voor vertalingen of gerelateerde lijsten.
3. Een andere query string of een andere taal krijgt een eigen cache-entry, zoals nu.
4. Wordt een tag geflusht van een lookup die tijdens het renderen is gedaan (bijvoorbeeld `news:index`), dan wordt de pagina bij de volgende request opnieuw gerenderd.
5. Flushen op de eigen tags van de pagina werkt zoals nu.
6. Mislukt een geneste lookup door een fout van Drupal, dan wordt de response wel teruggegeven maar niet gecachet.
7. Dit werkt op een cache-store met tags (Redis, array) en zonder (file).

## Domeinmodel

- **Uitkomst:** de data van een response zoals die naar de frontend gaat, als arrays.
- **Geneste lookup:** een `CacheContent::remember()` die tijdens het renderen van een andere wordt aangeroepen.
- **Geneste tags:** de tags van die lookups. Ze komen in de tag-index bij de entry van de pagina.

## Risico's

- **Tijdsafhankelijke blokken blijven staan.** Een resource die bij het renderen op de klok kijkt ("evenementen vanaf vandaag", KNAW's `PublishDateCutoff` van 15 minuten) ververst pas als de entry verloopt (`cms.cache.ttl`, standaard 24 uur) of geflusht wordt. Voorheen draaide die logica bij elke request.
- **Wijziging in een resource-class is pas zichtbaar na een cache-clear.** Voorheen direct, omdat `toArray()` elke request draaide.
- **Lege objecten.** Een lege `stdClass` in de output werd `{}` en wordt nu `[]`. In de responses van Grote Kerk Breda op acceptance komt dat niet voor.
- **Meer Drupal-calls na een flush.** Na het flushen van een geneste tag wordt ook de pagina zelf opnieuw opgehaald.
