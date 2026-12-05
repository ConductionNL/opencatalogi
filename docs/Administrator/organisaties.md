# Organisaties

Een catalogus en zijn publicaties horen bij een publicerende organisatie. OpenCatalogi bewaart die organisatie niet zelf: het gebruikt de gedeelde organisatie van OpenRegister (`nc-organisation` in het register `directory`). Daardoor zien alle apps dezelfde organisatie met dezelfde gegevens.

## Waar u de gegevens invult

Open in OpenCatalogi de pagina **Organisaties** en kies de organisatie. Het blok **Organisatie** toont in twee kolommen:

| Veld | Wat het is |
| --- | --- |
| Naam | De naam van de organisatie. |
| Samenvatting | Een korte omschrijving. |
| OIN | Het Organisatie-identificatienummer, zoals het in het OIN-register staat. |
| TOOI | De identificatie volgens de TOOI-waardelijsten (Thesauri en Ontologieën voor Overheidsinformatie). |
| RSIN | Het Rechtspersonen en Samenwerkingsverbanden Informatienummer. Het nummer moet de elfproef doorstaan, bijvoorbeeld `002220647`. Het gaat mee met elk document dat aan een publicatie van de organisatie wordt toegevoegd, zie [Publicerende en verantwoordelijke organisatie](../Users/publicerende-en-verantwoordelijke-organisatie.md). |
| PKI | De referentie naar het PKIoverheid-certificaat van de organisatie. |

Klik op een waarde om die te wijzigen. Met **Toevoegen** op de pagina Organisaties maakt u een nieuwe organisatie aan in de gedeelde organisatie van OpenRegister.

## Wie mag wijzigen

Alleen een beheerder van de organisatie mag de gegevens wijzigen. OpenRegister controleert dat bij elke wijziging; andere gebruikers kunnen de gegevens lezen en krijgen een weigering als zij iets opslaan.

## Verwijderen

Een organisatie verwijderen kan niet vanuit OpenCatalogi. OpenRegister weigert het verwijderen van een gedeelde organisatie, omdat andere apps en publicaties ernaar verwijzen. Twee dubbele organisaties voegt u samen in OpenRegister.

## Publicaties en catalogi van een organisatie

Onder het blok Organisatie staan de publicaties en catalogi die naar deze organisatie verwijzen, met hun aantallen ernaast.

## De rechten op een publicatie volgen de organisatie die zij noemt

Een publicatie noemt in het veld **Organisatie** de eenheid die haar publiceert. Vanaf schemaversie 0.0.27 van de publicatie volgen de rechten op die publicatie deze eenheid. OpenRegister zet de organisatie van het object bij elke wijziging gelijk aan het veld. Een medewerker die geen lid is van de genoemde organisatie kan de publicatie niet onder die organisatie opslaan; een beheerder wel. In het formulier biedt de keuzelijst alleen de organisaties waar de medewerker lid van is, en alle organisaties voor een beheerder.

### Na het bijwerken: bestaande publicaties gelijktrekken

Publicaties van voor deze versie kunnen nog de organisatie dragen die bij het aanmaken werd gezet. Trek ze één keer gelijk, eerst als proef:

```bash
# Toont elke publicatie waarvan het veld en de rechten verschillen, en verandert niets
php occ openregister:organisation:reconcile --register publication --schema publication

# Zet de rechten van die publicaties op de organisatie uit het veld
php occ openregister:organisation:reconcile --register publication --schema publication --apply
```

De proef eindigt met een regel als `Disagreeing 0, changed 0 (dry run, nothing written; add --apply to write)`. Staat daar 0, dan is er niets te doen.
