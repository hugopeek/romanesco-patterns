<?php
/**
 * RenderStructuredData
 *
 * Turn given schema.org properties into a proper JSON-LD array.
 *
 * All types are collected in a central graph object, which is initiated in the
 * Romanesco class.
 *
 * This plugin sets the initial data types for each page. Additional data can be
 * added via snippets, as long as they load the graph by reference. The final
 * JSON-LD output is added to the head by the renderStructuredData snippet.
 *
 * @depends https://github.com/spatie/schema-org
 *
 * @var modX $modx
 * @var array $scriptProperties
 * @var Romanesco $romanesco
 * @package romanesco
 */

use MODX\Revolution\modX;
use MODX\Revolution\modChunk;
use MODX\Revolution\modTemplate;
use FractalFarming\Romanesco\Romanesco;
use FractalFarming\Romanesco\Model\SocialConnect;
use FractalFarming\Romanesco\Model\SocialConnectResource;
use Spatie\SchemaOrg\Schema;
use Wa72\HtmlPageDom\HtmlPageCrawler;

if (!($modx->romanesco instanceof Romanesco)) {
    $modx->log(modX::LOG_LEVEL_ERROR, '[Romanesco3x] Romanesco service could not be loaded');
    return;
}
$romanesco = $modx->romanesco;

// Kill switch
if (!$romanesco->getConfigSetting('structured_data')) return;

switch ($modx->event->name) {
    case 'OnLoadWebDocument':

        // Get processed output of resource
        $content = &$modx->resource->_content;

        // Cached DOM output already includes structured data
        if ($content) {
            $cacheManager = $modx->getCacheManager();
            $cacheElementKey = '/dom.'. hash('xxh3', $_SERVER['REQUEST_URI']);
            $cacheOptions = [
                xPDO::OPT_CACHE_KEY => 'resource/' . $modx->resource->getCacheKey()
            ];
            $cachedOutput = $cacheManager->get($cacheElementKey, $cacheOptions);
            $isLoggedIn = $modx->user->hasSessionContext($modx->context->get('key'));
            if ($cachedOutput && !$isLoggedIn) {
                $modx->log(modX::LOG_LEVEL_DEBUG, '[Romanesco3x] Loading structured data from cache');
                break;
            }
        }

        // Get media source ID for logo path setting
        $cgSetting = $modx->getObject('cgSetting', ['key' => 'logo_path']);
        $logoPathMediaSourceID = (int)$cgSetting?->get('source') ?? '';

        // Assorted array of relevant data
        $data = [
            // System / context
            'siteStart' => $modx->getOption('site_start'),
            'siteName' => $modx->getOption('site_name'),
            'siteURL' => $modx->getOption('site_url'),
            'httpHost' => $modx->getOption('http_host'),
            'cultureKey' => $romanesco->getContextSetting('cultureKey', $modx->resource->get('context_key') ?? 'web', 'en'),
            
            'contactPage' => $modx->getOption('romanesco.contact_id'),
            'sitemapXML' => $modx->getOption('romanesco.sitemap_id'),

            // ClientConfig
            'clientType' => $romanesco->getConfigSetting('client_type'),
            'clientPhone' => $romanesco->getConfigSetting('client_phone'),
            'clientEmail' => $romanesco->getConfigSetting('client_email'),
            'clientAddressStreet' => $romanesco->getConfigSetting('client_address_street'),
            'clientAddressLocality' => $romanesco->getConfigSetting('client_address_locality'),
            'clientAddressRegion' => $romanesco->getConfigSetting('client_address_region'),
            'clientAddressCountry' => $romanesco->getConfigSetting('client_address_country'),
            'clientAddressPostcode' => $romanesco->getConfigSetting('client_address_postcode'),
            'clientAddressExtended' => $romanesco->getConfigSetting('client_address_extended'),
            'logoPath' => $romanesco->getMediaSourcePath($logoPathMediaSourceID, $romanesco->getConfigSetting('logo_path')),

            // Resource (if available)
            'pagetitle' => $modx->resource->get('pagetitle') ?? '',
            'longtitle' => $modx->resource->get('longtitle') ?? '',
            'menutitle' => $modx->resource->get('menutitle') ?? '',
            'description' => html_entity_decode($modx->resource->get('description') ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'introtext' => strip_tags(html_entity_decode($modx->resource->get('introtext') ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8')),
            'url' => $modx->resource->get('id') ? $modx->makeUrl($modx->resource->get('id'), null, null, 'full') : '',
            'context' => $modx->resource->get('context_key') ?? '',
            'publishedon' => $modx->resource->get('publishedon') ?? '',
            'editedon' => $modx->resource->get('editedon') ?? '',

            // Schema types
            'pageType' => 'WebPage',
            'orgType' => 'Organization',
        ];

        // Convert MODX timestamps to ISO 8601 for schema.org
        $data['publishedon'] = $data['publishedon'] ? date('c', strtotime($data['publishedon'])) : '';
        $data['editedon'] = $data['editedon'] ? date('c', strtotime($data['editedon'])) : $data['publishedon'];

        // Initialize main type
        $webPage = Schema::webPage()
            ->identifier($data['url'])
            ->name($data['longtitle'] ?: $data['pagetitle'])
            ->description($data['description'] ?: $data['introtext'])
            ->url($data['url'])
            ->inLanguage($data['cultureKey'])
            ->isPartOf(Schema::webSite()
                ->identifier($data['siteURL'] . '#website')
            )
        ;

        // Main entity for templates that describe a piece of content
        $article = null;

        // Set appropriate data for each template
        $query = $modx
            ->newQuery(modTemplate::class, [
                'id' => $modx->resource->get('template')
            ])
            ->select('templatename')
            ->prepare()
        ;
        $template = $modx->getValue($query);

        switch ($template) {
            case str_contains($template, 'Overview'):
                $data['pageType'] = 'CollectionPage';
                break;

            case str_contains($template, 'Detail'):
                $data['pageType'] = 'WebPage';
                break;

            case str_contains($template, 'Article'):
                $data['pageType'] = 'Article';

                $pubContainer = $modx->getOption('romanesco.publication_container_id');
                $pubContainer = $modx->getObject(\MODX\Revolution\modResource::class, $pubContainer);

                $authorId = (int)$modx->resource->getTVValue('author_id');
                $author = $authorId ? $modx->getObject(\MODX\Revolution\modResource::class, $authorId) : null;
                $authorUrl = $author ? $modx->makeUrl($authorId, null, null, 'full') : $data['siteURL'];
                $readingTime = (int)$modx->resource->getTVValue('reading_time');

                // Keep the Article separate from the WebPage, so the latter can
                // reference it as its main entity
                $article = Schema::article()
                    ->identifier($data['url'] . '#article')
                    ->headline($data['longtitle'] ?: $data['pagetitle'])
                    ->description($data['description'] ?: $data['introtext'])
                    ->url($data['url'])
                    ->mainEntityOfPage([
                        '@type' => 'WebPage',
                        '@id' => $data['url']
                    ])
                    ->datePublished($data['publishedon'])
                    ->dateModified($data['editedon'])
                    ->inLanguage($data['cultureKey'])
                    ->author(Schema::person()
                        ->identifier($authorUrl . '#person')
                        ->name($author ? $author->get('pagetitle') : $data['siteName'])
                        ->url($authorUrl)
                    )
                    ->publisher([
                        '@id' => $data['siteURL'] . '#organization'
                    ])
                ;

                $webPage->mainEntity(['@id' => $data['url'] . '#article']);

                if (is_object($pubContainer)) {
                    $article
                        ->isPartOf(Schema::blog()
                            ->identifier($data['siteURL'] . $pubContainer->get('uri') . '#publications')
                            ->name($pubContainer->get('pagetitle'))
                            ->publisher([
                                '@id' => $data['siteURL'] . '#organization'
                            ])
                        )
                    ;
                }

                if ($readingTime) {
                    $article->timeRequired("PT{$readingTime}M");
                }

                break;

            case str_contains($template, 'Person'):
                $data['pageType'] = 'ProfilePage';

                // Get profile picture
                $data['personImage'] = '';
                if ($image = $modx->resource->getTVValue('person_image')) {
                    $imagePath = $modx->runSnippet('ImagePlus', [
                        'value' => $image,
                        'options' => 'w=800&q=85&zc=1',
                    ]);
                    $data['personImage'] = $data['siteURL'] . ltrim($imagePath, '/');
                }

                // Get social connections attached to resource
                $resourceFields = $modx->resource->toArray();
                $templateVars = $modx->resource->getTemplateVars();
                foreach ($templateVars as $tv) {
                    $resourceFields[$tv->get('name')] = $tv->get('value');
                }
                $socialConnections = $modx->getCollection(SocialConnectResource::class, [
                    'parent_id' => $modx->resource->get('id'),
                    'active' => 1
                ]);
                $data['sameAs'] = [];
                foreach ($socialConnections as $connection) {
                    $urlContent = $connection->get('url');
                    $chunk = $modx->newObject(modChunk::class);
                    $chunk->setContent($urlContent);
                    $chunk->setProperties($resourceFields);
                    $chunk->setCacheable(false);
                    $sameAsUrl = $chunk->process([
                        'name' => $connection->get('name'),
                        'title' => $connection->get('title'),
                        'username' => $connection->get('username'),
                    ]);
                    if (stripos($sameAsUrl, 'mailto:') !== 0) {
                        $data['sameAs'][] = $sameAsUrl;
                    }
                }

                // Get data from TVs
                $data = array_merge($data, [
                    'personFirstname' => $modx->resource->getTVValue('person_firstname') ?? '',
                    'personLastname' => $modx->resource->getTVValue('person_lastname') ?? '',
                    'personJobtitle' => $modx->resource->getTVValue('person_jobtitle') ?? '',
                    'personEmail' => $modx->resource->getTVValue('contact_email') ?? '',
                    'personPhone' => $modx->resource->getTVValue('contact_phone') ?? '',
                ]);

                $webPage = Schema::profilePage();
                $webPage
                    ->identifier($data['url'])
                    ->name($data['longtitle'] ?: $data['pagetitle'])
                    ->description($data['description'] ?: $data['introtext'])
                    ->url($data['url'])
                    ->inLanguage($data['cultureKey'])
                    ->dateCreated($data['publishedon'])
                    ->dateModified($data['editedon'])
                    ->isPartOf(Schema::webSite()
                        ->identifier($data['siteURL'] . '#website')
                    )
                    ->mainEntity(Schema::person()
                        ->identifier($data['url'] . '#person')
                        ->url($data['url'])
                        ->name($data['pagetitle'])
                        ->email($data['personEmail'])
                        ->telephone($data['personPhone'])
                        ->jobTitle($data['personJobtitle'])
                        ->sameAs($data['sameAs'])
                        ->worksFor($data['clientType'] == 'organization' ? ['@id' => $data['siteURL'] . '#organization'] : null)
                        ->image(Schema::imageObject()
                            ->identifier($data['url'] . '#personImage')
                            ->url($data['personImage'])
                        )
                    )
                ;
                break;
        }

        // Set overview image
        $image = $modx->resource->getTVValue('overview_img_wide') ?: $modx->resource->getTVValue('overview_img_landscape');
        $maxThumbWidth = $romanesco->getConfigSetting('max_thumb_width');
        $imgQuality = $modx->getOption('romanesco.img_quality');
        if ($image) {
            $imagePath = $modx->runSnippet('ImagePlus', [
                'value' => $image,
                'options' => "w=$maxThumbWidth&q=$imgQuality&zc=1",
            ]);
            $imageId = $data['url'] . '#image';
            $imageObject = Schema::imageObject()
                ->identifier($imageId)
                ->url($data['siteURL'] . ltrim($imagePath, '/'))
            ;
            $webPage->image($imageObject);
            if ($article) {
                $article->image(['@id' => $imageId]);
            }
        }

        // Reference the graph object initialized in the Romanesco class
        $graph = &$romanesco->structuredData;

        // Website and site owner are added on every page, so references in
        // other types (e.g. Article publisher) resolve within the same graph
        $graph
            ->webSite()
            ->identifier($data['siteURL'] . "#website")
            ->name($data['siteName'])
            ->url($data['siteURL'])
            ->inLanguage($data['cultureKey'])
            ->publisher(Schema::{$data['clientType']}()
                ->identifier($data['siteURL'] . '#' . $data['clientType'])
            )
        ;

        if ($data['clientType'] == 'organization') {
            $graph
                ->{$data['orgType']}()
                ->identifier($data['siteURL'] . '#organization')
                ->name($data['siteName'])
                ->url($data['siteURL'])
                ->logo(Schema::imageObject()
                    ->identifier($data['siteURL'] . "#logo")
                    ->url($data['siteURL'] . $data['logoPath'])
                    ->caption($data['siteName'] . " logo")
                )
            ;
        }
        //@todo: Person type is not correct here
        if ($data['clientType'] == 'person') {
            $graph
                ->person()
                ->identifier($data['siteURL'] . '#person')
                ->name($data['siteName'])
                ->url($data['siteURL'])
            ;
        }

        // Rich details are only added on home and contact pages
        if (in_array($modx->resource->get('id'), [ $data['siteStart'],$data['contactPage'] ])) {
            if ($data['clientType'] == 'organization') {
                $socialConnections = $modx->getCollection(SocialConnect::class, [
                    'parent_id' => 0,
                    'active' => 1
                ]);
                $data['sameAs'] = [];
                foreach ($socialConnections as $connection) {
                    $urlContent = $connection->get('url');
                    $chunk = $modx->newObject(modChunk::class);
                    $chunk->setContent($urlContent);
                    $chunk->setCacheable(false);
                    $sameAsUrl = $chunk->process([
                        'name' => $connection->get('name'),
                        'title' => $connection->get('title'),
                        'username' => $connection->get('username'),
                    ]);
                    if (stripos($sameAsUrl, 'mailto:') !== 0) {
                        $data['sameAs'][] = $sameAsUrl;
                    }
                }

                $graph
                    ->{$data['orgType']}()
                    ->telephone($data['clientPhone'])
                    ->email($data['clientEmail'])
                    ->sameAs($data['sameAs'])
                    ->address(Schema::postalAddress()
                        ->streetAddress($data['clientAddressStreet'])
                        ->addressLocality($data['clientAddressLocality'])
                        ->addressRegion($data['clientAddressRegion'])
                        ->addressCountry($data['clientAddressCountry'])
                        ->postalCode($data['clientAddressPostcode'])
                    )
                ;
            }
            //@todo: Person type is not correct here
            if ($data['clientType'] == 'person') {
                $graph
                    ->person()
                    ->telephone($data['clientPhone'])
                    ->email($data['clientEmail'])
                ;
            }
        }

        // Compose graph
        $graph->add($webPage);

        if ($article) {
            $graph->add($article);
        }

        // Store options array for reuse
        $romanesco->setSchemaOptions($data);

        break;

    case 'OnWebPagePrerender':
        $graph = &$romanesco->structuredData;
        $data = $romanesco->getSchemaOptions();

        // Check if content type is text/html, and not an AJAX response
        if (!in_array($modx->resource->get('content_type'), [1,11]) || ($_REQUEST['mode'] ?? '') == 'ajax') {
            break;
        }

        // Load custom data (runsnippet doesn't run if snippet doesn't snip)
        $modx->runSnippet('structuredDataTheme', ['data' => $data]);

        // Add consolidated JSON-LD graph to the HTML
        // Setting a placeholder or using regClientStartupHtmlBlock doesn't work
        //  here, so we're relying on our trusted friend HtmlPageDom again.
        $content = &$modx->resource->_output;
        $dom = new HtmlPageCrawler($content);

        // Minify the output based on config setting
        $flags = JSON_UNESCAPED_SLASHES;
        if (!$romanesco->getConfigSetting('minify_css_js')) {
            $flags |= JSON_PRETTY_PRINT;
        }
        $dom->filter('script#structured-data')
            ->setInnerHtml(json_encode($graph, $flags))
        ;

        $content = $dom->saveHTML();

        break;
}