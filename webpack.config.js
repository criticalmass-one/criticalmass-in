const Encore = require('@symfony/webpack-encore');

// Manually configure the runtime environment if not already configured yet by the "encore" command.
// It's useful when you use tools that rely on webpack.config.js file.
if (!Encore.isRuntimeEnvironmentConfigured()) {
    Encore.configureRuntimeEnvironment(process.env.NODE_ENV || 'dev');
}

Encore
    // directory where compiled assets will be stored
    .setOutputPath('public/build/')
    // public path used by the web server to access the output path
    .setPublicPath('/build')
    // only needed for CDN's or sub-directory deploy
    //.setManifestKeyPrefix('build/')

    /*
     * ENTRY CONFIG
     *
     * Each entry will result in one JavaScript file (e.g. app.js)
     * and one CSS file (e.g. app.css) if your JavaScript imports CSS.
     */
    .addEntry('app', './assets/app.js')
    .addEntry('app-v2', './assets/app-v2.js')

    // enables the Symfony UX Stimulus bridge (used in assets/bootstrap.js)
    .enableStimulusBridge('./assets/controllers.json')

    // When enabled, Webpack "splits" your files into smaller pieces for greater optimization.
    .splitEntryChunks()

    // will require an extra script tag for runtime.js
    // but, you probably want this, unless you're building a single-page app
    .enableSingleRuntimeChunk()

    /*
     * FEATURE CONFIG
     *
     * Enable & configure other features below. For a full
     * list of features, see:
     * https://symfony.com/doc/current/frontend.html#adding-more-features
     */
    .cleanupOutputBeforeBuild()
    .enableBuildNotifications()
    .enableSourceMaps(!Encore.isProduction())
    // enables hashed filenames (e.g. app.abc123.css)
    .enableVersioning(Encore.isProduction())

    // enables @babel/preset-env polyfills
    .configureBabelPresetEnv((config) => {
        config.useBuiltIns = 'usage';
        config.corejs = 3;
        config.targets = 'defaults';
    })

    // enables Sass/SCSS support
    .enableSassLoader((options) => {
        options.api = 'modern-compiler';
    })

    // Der MapLibre-Worker (siehe base_map_controller.js) wird als Datei
    // ausgeliefert, nicht gebuendelt. Endung .js statt .mjs: nginx kennt .mjs
    // nicht und schickte sie als application/octet-stream, was der Browser
    // fuer einen Modul-Worker ablehnt.
    .addRule({
        test: /maplibre-gl-worker\.mjs$/,
        type: 'asset/resource',
        generator: {
            filename: Encore.isProduction() ? '[name].[contenthash:8].js' : '[name].js',
        },
    })

    // uncomment if you use TypeScript
    //.enableTypeScriptLoader()

    // uncomment if you use React
    //.enableReactPreset()

    // uncomment to get integrity="..." attributes on your script & link tags
    // requires WebpackEncoreBundle 1.4 or higher
    //.enableIntegrityHashes(Encore.isProduction())

    // Kein autoProvidejQuery(): Bootstrap 5 fragt nach einem globalen jQuery
    // und zog es so auf jede Seite (~90 KB). DataTables und bootstrap-slider
    // importieren jQuery selbst und laden es nur, wo sie gebraucht werden.
;

module.exports = Encore.getWebpackConfig();
