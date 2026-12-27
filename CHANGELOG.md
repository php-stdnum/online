# Changelog

Changes follow [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- Verify intra-EU VAT registration through the Commission’s public REST API with an explicit three-way verdict. Supply PSR-17 request and stream factories for JSON POST. Migrate from the core v0.5.1 client with optional PSR-16 caching and separate controls for returning and storing trader details.
- Look up institutional records in France, Norway, Finland, Poland, the UK and Ireland. Check Swiss UID assignment and VAT status separately.
- Query Romanian tax status individually or in batches under one shared request budget. Look up Czech organizations, Polish domestic VAT status and French communes, and check US organization directory listings.
- Retrieve research organization and publication metadata from ROR, Crossref, DataCite and the DOI Foundation. Select the source explicitly for each operation.
