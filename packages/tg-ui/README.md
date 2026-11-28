# TG UI

TG UI is a reusable Laravel 13 package based on the Tabletop Gaymers Inventory visual framework. It includes a responsive page shell, density and color tokens, Blade components, interaction scripts, print styles, and an optional Style Guide with working examples.

## Install in another TG app

1. Copy this directory to `packages/tg-ui` in the other Laravel app. If using the ZIP, extract it into the app's `packages/` directory. The archive already contains the `tg-ui/` folder. Track that folder so a fresh checkout and deploy can resolve the Composer path.
2. From the Laravel app root, run:

   ```sh
   composer config repositories.tg-ui path packages/tg-ui
   composer require tabletopgaymers/tg-ui:0.1.0
   php artisan vendor:publish --tag=tg-ui-assets
   ```

3. Add `TG_UI_GUIDE_ENABLED=true` to your local `.env` and open `/style-guide`. If your app caches configuration or routes locally, clear its caches after changing the setting. The guide defaults to disabled and is available only in the `local` environment unless configured otherwise.
4. On each deployment, run `php artisan vendor:publish --tag=tg-ui-assets --force` after Composer install and before activating the release. Keep the package's compiled `public/` directory in the source copied into the app. npm is only required when rebuilding the package itself.

Laravel discovers the service provider automatically. If the app disables discovery, register `TabletopGaymers\Ui\UiServiceProvider::class` in `bootstrap/providers.php`. To configure a different guide path, approved hosted development environment, or authentication middleware, publish the configuration with `php artisan vendor:publish --tag=tg-ui-config`. Review the route prefix against the host app's existing routes. For a hosted guide, use the host's existing access middleware. Build Laravel's route and configuration caches separately for each environment, and refresh them after changing the Guide settings.

## Build a page

```blade
<x-tg-ui::app.shell
    title="Projects"
    :navigation="[['label' => 'Projects', 'href' => url('/projects'), 'current' => true]]"
>
    <x-tg-ui::app.panel-stack>
        <section class="app-content">
            <h1>Projects</h1>
            <x-tg-ui::app.action variant="new" :href="url('/projects/create')" />
        </section>
    </x-tg-ui::app.panel-stack>
</x-tg-ui::app.shell>
```

The shell loads the runtime assets automatically. Use it once per page. It accepts the host app's navigation links and optional `head`, `headerActions`, and `footer` slots. Set `density` to `compact`, `standard`, or `spacious` from your app's preferences. Add `data-density-preview` to a select with those values for a temporary visual preview.

Blade component names are scoped to `tg-ui::app`, `tg-ui::workflow`, and `tg-ui::print`. [Component and behavior reference](COMPONENTS.md)

## Adapt and maintain

- Start with the rendered Style Guide. Its pages cover presentation, forms, notices, workflow controls, a tabbed form, grouped tables, and print. The examples use fictional data. The tabbed form stores its sample inputs in browser storage.
- Edit the authored CSS and JavaScript under `resources/`. Change shared colors and density rules in [theme.css](resources/css/theme.css), and typography and breakpoints in [settings.css](resources/css/settings.css). When adopting the shell in an existing app, check for overlapping resets and generic notice classes. The compiled stylesheet includes Tailwind Preflight and is designed as the page's visual foundation.
- To regenerate assets, run `npm ci` and `npm run build` from the package directory with Node 24. Commit or distribute the resulting `public/` files, including any chunks. Publish the new assets after updating the package in a consumer app. Update the relevant Guide specimen when changing a shared component.
- Keep routing, authentication, validation, persistence, and business actions in the host app. Inventory-only examples that depend on its catalog, roles, or data are excluded.

## Provenance

Adapted from Tabletop Gaymers Inventory revision `0d2be23758774eab39c91afc025d1fb0b14155ba`. The inventory styles and component pattern are retained; navigation, status configuration and optional Guide registration belong to the package. [MIT license](LICENSE) · [Tailwind license](licenses/tailwindcss.txt)
