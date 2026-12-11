<?php
declare(strict_types=1);

/*
 * SEO / GEO / AEO head tags for the public website.
 * Called from site_start() in lib/site.php. Self-contained: if anything here fails, the page still renders.
 */

function seo_jsonld(array $data): string
{
    $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);
    return $json ? '<script type="application/ld+json">' . $json . "</script>\n" : '';
}

function seo_head(string $title, string $desc, string $canon, string $active = ''): string
{
    try {
        $base = 'https://leadswave.digital';
        $img = $base . '/assets/og-image.png';
        $e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $out = '';

        // Social cards + language targeting (English, worldwide; India first)
        $out .= '<meta property="og:image" content="' . $img . '">' . "\n";
        $out .= '<meta property="og:image:width" content="1200"><meta property="og:image:height" content="630">' . "\n";
        $out .= '<meta property="og:site_name" content="LeadWave"><meta property="og:locale" content="en_IN">' . "\n";
        $out .= '<meta name="twitter:card" content="summary_large_image">' . "\n";
        $out .= '<meta name="twitter:title" content="' . $e($title) . '"><meta name="twitter:description" content="' . $e($desc) . '">' . "\n";
        $out .= '<meta name="twitter:image" content="' . $img . '">' . "\n";
        $out .= '<link rel="alternate" hreflang="en" href="' . $e($canon) . '">' . "\n";
        $out .= '<link rel="alternate" hreflang="en-IN" href="' . $e($canon) . '">' . "\n";
        $out .= '<link rel="alternate" hreflang="x-default" href="' . $e($canon) . '">' . "\n";
        $out .= '<link rel="alternate" type="text/plain" title="LLM summary" href="' . $base . '/llms.txt">' . "\n";
        $out .= '<meta name="robots" content="max-image-preview:large, max-snippet:-1">' . "\n";

        $org = [
            '@type' => 'Organization',
            '@id' => $base . '/#org',
            'name' => 'LeadWave',
            'url' => $base . '/',
            'logo' => $base . '/assets/favicon.svg',
            'description' => 'LeadWave is a WhatsApp Business API platform for small businesses and agencies: shared team inbox, broadcasts, chatbot flows, ad-lead tracking and landing pages.',
            'parentOrganization' => [
                '@type' => 'Organization',
                'name' => 'QuickInsight Marketing Solutions Pvt Ltd',
                'url' => 'https://www.quickinsightsolutions.com',
            ],
            'founder' => ['@type' => 'Person', 'name' => 'Dinesh Reddy'],
            'address' => ['@type' => 'PostalAddress', 'addressLocality' => 'Hyderabad', 'addressRegion' => 'Telangana', 'addressCountry' => 'IN'],
            'areaServed' => 'Worldwide',
            'contactPoint' => [[
                '@type' => 'ContactPoint',
                'contactType' => 'sales',
                'telephone' => '+91-90597-46776',
                'email' => 'quickinsightsolutions@gmail.com',
                'availableLanguage' => ['English', 'Hindi', 'Telugu'],
            ]],
        ];
        $site = [
            '@type' => 'WebSite',
            '@id' => $base . '/#website',
            'name' => 'LeadWave',
            'url' => $base . '/',
            'publisher' => ['@id' => $base . '/#org'],
            'inLanguage' => 'en',
        ];
        $app = [
            '@type' => 'SoftwareApplication',
            '@id' => $base . '/#app',
            'name' => 'LeadWave',
            'applicationCategory' => 'BusinessApplication',
            'applicationSubCategory' => 'WhatsApp Business API platform',
            'operatingSystem' => 'Web',
            'url' => $base . '/',
            'description' => 'Official WhatsApp Business API platform: shared team inbox, broadcasts to opted-in contacts, chatbot flows and automations, Click-to-WhatsApp ad attribution with Meta Conversions API, landing pages, catalog, orders and Razorpay payments. 14-day free trial.',
            'featureList' => [
                'Shared WhatsApp team inbox with assignment',
                'WhatsApp broadcasts with images, PDFs and buttons',
                'Chatbot flow builder and automations',
                'Click-to-WhatsApp ad attribution and Meta Conversions API',
                'Landing pages that send leads to WhatsApp',
                'Catalog, orders and Razorpay payment links',
                'Self-serve WhatsApp number connection via Meta Embedded Signup',
            ],
            'offers' => [
                '@type' => 'AggregateOffer',
                'priceCurrency' => 'INR',
                'lowPrice' => '999',
                'highPrice' => '5999',
                'offerCount' => 3,
                'offers' => [
                    ['@type' => 'Offer', 'name' => 'Starter', 'price' => '999', 'priceCurrency' => 'INR', 'url' => $base . '/pricing'],
                    ['@type' => 'Offer', 'name' => 'Growth', 'price' => '2499', 'priceCurrency' => 'INR', 'url' => $base . '/pricing'],
                    ['@type' => 'Offer', 'name' => 'Agency', 'price' => '5999', 'priceCurrency' => 'INR', 'url' => $base . '/pricing'],
                ],
            ],
            'publisher' => ['@id' => $base . '/#org'],
        ];

        $graph = [$org, $site];
        if (in_array($active, ['home', 'features', 'pricing', 'landing-pages'], true)) $graph[] = $app;

        // Breadcrumbs for inner pages
        $path = parse_url($canon, PHP_URL_PATH) ?: '/';
        if ($path !== '/' && $path !== '') {
            $graph[] = [
                '@type' => 'BreadcrumbList',
                'itemListElement' => [
                    ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => $base . '/'],
                    ['@type' => 'ListItem', 'position' => 2, 'name' => trim(explode('|', $title)[0]), 'item' => $canon],
                ],
            ];
        }

        // FAQ answers shown on the home page (kept in sync with index.php)
        if ($active === 'home') {
            $faq = [
                ['Is this the official WhatsApp API?', "Yes. LeadWave connects to the WhatsApp Business Platform (Cloud API) run by Meta. Your business gets a verified display name and messages are sent through Meta's own servers, not through unofficial tools that get numbers banned."],
                ['Can I use my current WhatsApp number?', 'Usually yes. A number already on the WhatsApp Business app can be moved to the API, and our team handles that during free setup. If you would rather keep that number on your phone, we can set up a new number for LeadWave.'],
                ['What does WhatsApp itself charge?', "Replies to customers within 24 hours of their last message are free. Template messages you start (offers, reminders, follow-ups) are charged by Meta per message at its published India rates, billed to your WhatsApp account. LeadWave's plan fee is separate."],
                ['Can I message people who never contacted me?', "Only if they agreed to hear from you, for example by ticking the opt-in box on a LeadWave landing page. LeadWave records each contact's opt-in and handles STOP replies automatically, which keeps your number in good standing."],
                ['What happens when the trial ends?', "Your data stays safe. Choose a plan to keep using LeadWave, or tell us and we'll delete your account. Nothing is charged automatically."],
            ];
            $graph[] = [
                '@type' => 'FAQPage',
                'mainEntity' => array_map(static fn($qa) => [
                    '@type' => 'Question',
                    'name' => $qa[0],
                    'acceptedAnswer' => ['@type' => 'Answer', 'text' => $qa[1]],
                ], $faq),
            ];
        }

        $out .= seo_jsonld(['@context' => 'https://schema.org', '@graph' => $graph]);
        return $out;
    } catch (Throwable $e) {
        return '';
    }
}
