## ADDED Requirements

### Requirement: The federated publication page is manifest configuration

The page that shows a publication another instance holds MUST be declared in `src/manifest.json` as a detail page over the endpoint source, without a custom Vue view. The record and its attachments MUST still be answered from the source at the time of the request.

#### Scenario: The page is declared in the manifest
- **GIVEN** the page `FederatedPublication` on `/federation/publications/:id`
- **WHEN** it loads
- **THEN** the manifest declares it as `type: "detail"` over `entitySource: "endpoint"` (`/apps/opencatalogi/api/federation/publications/{id}`) with a facts widget and an attachments list over `.../attachments` (`responsePath: "results"`), and `FederatedPublicationView` is no longer a routed `type: "custom"` page

#### Scenario: The facts and attachments are shown
- **GIVEN** a publication the source answers with an organisation, a publication date and attachments
- **WHEN** the page loads
- **THEN** the facts card shows the organisation, the date and the source, and each attachment is listed by its title, name or file name and links to the source's download URL

#### Scenario: The page links to the source
- **GIVEN** a publication whose answer names the source's own page
- **WHEN** the page loads
- **THEN** "Open at the source" links to that page

#### Scenario: A record that cannot be read
- **GIVEN** a record id that does not exist or that the reader may not see
- **WHEN** the page loads
- **THEN** the shared not-found state renders
