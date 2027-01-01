# Harvest conflict endpoint

One route, `GET /api/harvest/conflicts`, lists the harvest conflicts of every source with the publication each collides with, so the Harvest review page can become a manifest index page over it. The join that `src/services/harvestReview.js` does in the browser moves to the server.

Story: ConductionNL/opencatalogi#4214. The bulk resolve route is a separate story.
