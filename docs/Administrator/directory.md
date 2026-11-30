# Directory

De directory vormt het overzicht van alle andere (externe) catalogi die bij jouw installatie bekend zijn. Een Catalogus die bij jouw installatie bekend is noemen een listing (als in is gelist op jouw directory).

## Opzetten federatief netwerk

Directories worden tussen installaties onderling uitgewisseld en geupdate. Je hoeft dus nooit handmatig catalogi van andere toe te voegen aan jouw catalogus.

### Herhaalpogingen bij het aankondigen

Als jouw installatie zich bij een andere directory aankondigt, zet OpenCatalogi die aankondiging in de wachtrij van OpenRegister. OpenRegister verstuurt haar en probeert het opnieuw als de andere kant niet antwoordt: drie pogingen met een oplopende wachttijd en 30 seconden per poging. Die instellingen staan op de webhook `opencatalogi.federation.broadcast` in OpenRegister; daar pas je ze ook aan. Hoe elke aankondiging ervoor staat, zie je met `GET /apps/opencatalogi/api/federation/broadcasts` (alleen beheerders).

De instellingen `broadcast_max_retries` en `broadcast_request_timeout` van OpenCatalogi bestaan niet meer en worden niet meer gelezen. Zonder de wachtrij van OpenRegister (een oudere OpenRegister, of een host op de lijst `local_federation_hosts`) verstuurt OpenCatalogi de aankondiging zelf, in een enkele poging.

## Listing

Bij een listing kan je de volgende zaken aanpassen.
