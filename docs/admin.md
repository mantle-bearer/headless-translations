# Administrator guide

All screens live under the **Translations** menu.

## Settings

- **Languages** — target locales (comma-separated), source locale (blank = site language), and whether to translate image `alt` text.
- **Automatic translation** — off by default. Enable it, choose eligible post types, target languages (blank = all configured), a connection, whether to retranslate when published source text changes, and whether to protect manually edited translations.
- **Queue** — pause/resume, set the maximum posts per translation batch (1–200; default 10), and set how many queued jobs each cron tick or **Process now** run handles.
- **Custom fields (ACF)** — a JSON map of post type → ACF field keys to translate, and a separate map of fields exposed publicly over REST. Selecting a field for translation does not expose it; public exposure needs the second list.
- **Maintenance** — opt in to deleting all plugin data on uninstall (off by default, so uninstalling never loses translations).

## AI connections

Add a connection (type, model, key, optional base URL). The key is write-only — leave it blank to keep the existing one. Use **Test** to verify. You can mark one connection the default and enable a local/self-hosted endpoint per connection.

### Azure Translator (F0 or S1)

1. In the Azure portal, create a **Translator** resource. Select a subscription and resource group, choose **Global** unless you need a geographic region, then choose **F0** (free allowance) or **S1** (paid usage). Azure's current tiers and account credits are described in [Translator pricing](https://azure.microsoft.com/en-us/pricing/details/translator/) and [Azure free-account terms](https://learn.microsoft.com/en-us/azure/cost-management-billing/manage/create-free-services).
2. After deployment, open the resource's **Keys and Endpoint** page. Copy one key. For a regional resource, also copy its region and Text Translation endpoint. [Azure setup instructions](https://learn.microsoft.com/en-us/azure/cognitive-services/translator/how-to-create-translator-resource).
3. Under **Translations → AI connections**, add a connection with provider type `azure`. Paste the key. Leave **Model identifier** blank. For a global resource, the default endpoint works without a region. For a regional resource, enter the Azure region and the endpoint from the portal. Select **Make this the default connection** if desired, then save and press **Test**.
4. Select the Azure connection when starting a translation batch, or choose it for automatic translation under **Translations → Settings**. F0 and S1 use the same plugin configuration; the pricing tier is selected in Azure.

## Translate (batch)

1. Pick a content type, optionally filter by taxonomy/term, status and search, then **Load content**.
2. Select up to the configured batch limit (default 10; change it under **Translations → Settings → Queue**). Selections remain checked while you page through the loaded results.
3. Choose target languages and a connection. By default only missing languages are translated; tick **Replace existing** to redo them, and keep **Protect manually edited** on to avoid overwriting hand-edited translations.
4. **Start translation** queues background jobs and returns a count. Watch progress on the **Jobs** screen.

## Jobs

Status counts, stalled-job health, pause/resume, and per-job retry/cancel. See `queue.md` for how the queue is driven on low-traffic/headless sites.

## Post editor

The **Translations** meta box works in the block and classic editors. Translate all languages at once or one at a time; each language shows progress and errors, and `manual`/`outdated` badges. Translation uses the last **saved** version of the post, so save first. Generated text fills the fields for review — update the post to store it. A later save from an already-open editor cannot overwrite a newer background translation.

Field visibility can be hidden globally or by capability; hiding never deletes data or disables automation.
