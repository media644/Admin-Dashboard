<?php
/* First contents of the database: the services, packages, prices and add ons from the
   client's price sheet, plus default settings. After the first run, everything here is
   edited in the admin; catalog_sync() brings an existing database up to a new price
   sheet once (see SCHEMA_VERSION in db.php). */
defined('CDI') || exit;

/* The price sheet (December 2026). Drone coverage is part of the packages and never an add
   on (the client's change, December 30, 2026). Money is in cents. */
function catalog_data(): array
{
    return json_decode(<<<'JSON'
{
 "services": [
  {
   "slug": "residential",
   "name": "Residential real estate",
   "description": "Photos, drone photos, twilight shots, virtual tours and floor plans that help listings stand out.",
   "image": "assets/photos/2026/11/CDI02313_twilight_f06bf0a8",
   "duration": 120,
   "sort": 1
  },
  {
   "slug": "commercial",
   "name": "Commercial real estate",
   "description": "Exteriors, interiors and drone photos for offices, retail, restaurants and multiunit sites.",
   "image": "assets/photos/2026/11/Drone-2",
   "duration": 120,
   "sort": 2
  },
  {
   "slug": "construction",
   "name": "Construction progress",
   "description": "Repeat photos from the same vantage points, so you can watch the build move forward.",
   "image": "assets/photos/2026/06/Birchmeier-Recent-1",
   "duration": 120,
   "sort": 3
  },
  {
   "slug": "events",
   "name": "Events",
   "description": "Festivals, races, galas and community days, covered from start to finish.",
   "image": "assets/photos/2026/11/Drone-1-EDIT-3",
   "duration": 120,
   "sort": 4
  },
  {
   "slug": "sports",
   "name": "Sports",
   "description": "Game day action for teams, leagues, schools and families.",
   "image": "assets/photos/2026/11/CDI01076",
   "duration": 120,
   "sort": 5
  },
  {
   "slug": "business",
   "name": "Business promo",
   "description": "Photos that introduce customers to your space, your people and what you do.",
   "image": "assets/photos/2026/06/ZMX03321",
   "duration": 120,
   "sort": 6
  },
  {
   "slug": "food",
   "name": "Food photography",
   "description": "Menu ready dishes and drinks, lit and styled to look as good as they taste.",
   "image": "assets/photos/2026/11/CDI03232",
   "duration": 120,
   "sort": 7
  },
  {
   "slug": "headshots",
   "name": "Professional headshots",
   "description": "Clean, consistent headshots for professionals, teams and company sites.",
   "image": "assets/photos/2026/11/CDI07695",
   "duration": 60,
   "sort": 8
  }
 ],
 "categories": [
  {
   "slug": "real-estate",
   "service": "residential",
   "title": "Real Estate Media",
   "intro": "Complete listing packages, priced by the size of the property. Homes over 7,500 SQ FT get a custom quote.",
   "sizes": [
    "Up to 2,000 SQ FT",
    "2,001 to 3,500 SQ FT",
    "3,501 to 5,000 SQ FT",
    "5,001 to 7,500 SQ FT"
   ],
   "cols": 2,
   "sort": 1,
   "packages": [
    {
     "title": "Essentials Package",
     "full_name": "Essentials Package",
     "price": 35000,
     "tiers": [
      35000,
      45000,
      60000,
      85000
     ],
     "bullets": [
      "Unlimited HDR Photos",
      "Drone Photos Included",
      "Zillow Virtual Tour",
      "Floor Plan",
      "1 Virtual Twilight Photo"
     ],
     "duration": null,
     "sort": 1
    },
    {
     "title": "Premium Package",
     "full_name": "Premium Package",
     "price": 60000,
     "tiers": [
      60000,
      75000,
      90000,
      110000
     ],
     "bullets": [
      "Unlimited HDR Photos",
      "Drone Photos and Video Included",
      "Zillow Virtual Tour",
      "Floor Plan",
      "2 Virtual Twilight Photos",
      "1 4K Listing Video (Horizontal or Vertical)",
      "1 AI Generated Video Using Best HDR Photos"
     ],
     "duration": null,
     "sort": 2
    }
   ],
   "addons": [
    {
     "name": "Amenity Photos",
     "note": null,
     "price": 7500,
     "tiers": null,
     "sort": 1
    },
    {
     "name": "AI Generated Video",
     "note": null,
     "price": 5000,
     "tiers": null,
     "sort": 2
    },
    {
     "name": "Agent on Camera",
     "note": "Added to any 4K Listing Video",
     "price": 5000,
     "tiers": null,
     "sort": 3
    },
    {
     "name": "Virtual Staging",
     "note": "Per photo",
     "price": 3000,
     "tiers": null,
     "sort": 4
    },
    {
     "name": "Object Removal, small",
     "note": "Per object",
     "price": 2000,
     "tiers": null,
     "sort": 5
    },
    {
     "name": "Object Removal, large",
     "note": "Per object",
     "price": 3000,
     "tiers": null,
     "sort": 6
    },
    {
     "name": "4K Listing Video",
     "note": "Added to an Essentials package. Horizontal or vertical.",
     "price": 20000,
     "tiers": [
      20000,
      27500,
      40000,
      60000
     ],
     "sort": 7
    }
   ],
   "note_title": "Over 7,500 SQ FT",
   "note_text": "Contact for custom quote."
  },
  {
   "slug": "sports",
   "service": "sports",
   "title": "Sports Media Coverage",
   "intro": "Coverage of 1 game, up to 3 hours. Highlight videos up to 2 minutes.",
   "sizes": [],
   "cols": 2,
   "sort": 2,
   "packages": [
    {
     "title": "Individual Athlete Highlight Reel",
     "full_name": "Individual Athlete Highlight Reel",
     "price": 30000,
     "tiers": null,
     "bullets": [
      "1 game, up to 3 hours",
      "Highlight video up to 2 minutes",
      "Drone video included, if airspace allows"
     ],
     "duration": null,
     "sort": 1
    },
    {
     "title": "Individual Athlete Highlight Media Package",
     "full_name": "Individual Athlete Highlight Media Package",
     "price": 60000,
     "tiers": null,
     "bullets": [
      "1 game, up to 3 hours",
      "Highlight video up to 2 minutes",
      "Up to 10 edited photos",
      "Drone photos and video included, if airspace allows"
     ],
     "duration": null,
     "sort": 2
    },
    {
     "title": "Team Highlight Reel",
     "full_name": "Team Highlight Reel",
     "price": 50000,
     "tiers": null,
     "bullets": [
      "1 game, up to 3 hours",
      "Highlight video up to 2 minutes",
      "Drone video included, if airspace allows"
     ],
     "duration": null,
     "sort": 3
    },
    {
     "title": "Team Highlight Media Package",
     "full_name": "Team Highlight Media Package",
     "price": 90000,
     "tiers": null,
     "bullets": [
      "1 game, up to 3 hours",
      "Highlight video up to 2 minutes",
      "Up to 40 edited photos",
      "Drone photos and video included, if airspace allows"
     ],
     "duration": null,
     "sort": 4
    }
   ],
   "addons": [],
   "note_title": "Custom packages",
   "note_text": "Custom media and retainer packages available."
  },
  {
   "slug": "headshots",
   "service": "headshots",
   "title": "Professional Headshots",
   "intro": "Edited headshots for LinkedIn, websites, bios and marketing.",
   "sizes": [],
   "cols": 2,
   "sort": 3,
   "packages": [
    {
     "title": "Individual Session",
     "full_name": "Individual Session",
     "price": 25000,
     "tiers": null,
     "bullets": [
      "3 edited photos"
     ],
     "duration": null,
     "sort": 1
    },
    {
     "title": "Small Group Session",
     "full_name": "Small Group Session",
     "price": 75000,
     "tiers": null,
     "bullets": [
      "Up to 10 people",
      "20 edited photos"
     ],
     "duration": null,
     "sort": 2
    },
    {
     "title": "Medium Group Session",
     "full_name": "Medium Group Session",
     "price": 140000,
     "tiers": null,
     "bullets": [
      "Up to 20 people",
      "40 edited photos"
     ],
     "duration": null,
     "sort": 3
    },
    {
     "title": "Large Group Session",
     "full_name": "Large Group Session",
     "price": 250000,
     "tiers": null,
     "bullets": [
      "Up to 40 people",
      "80 edited photos"
     ],
     "duration": null,
     "sort": 4
    }
   ],
   "addons": [],
   "note_title": "Over 40 people",
   "note_text": "Contact for custom pricing."
  },
  {
   "slug": "commercial",
   "service": "commercial",
   "title": "Commercial Real Estate",
   "intro": "Interior and exterior ground photos plus exterior drone photos for listings, leasing and marketing, delivered in an online gallery. Video available on request.",
   "sizes": [],
   "cols": 2,
   "sort": 4,
   "packages": [
    {
     "title": "Small Space",
     "full_name": "Small Space, up to 3,000 SQ FT",
     "price": 50000,
     "tiers": null,
     "bullets": [
      "Up to 3,000 SQ FT",
      "50 photos",
      "Exterior drone photos included"
     ],
     "duration": null,
     "sort": 1
    },
    {
     "title": "Medium Space",
     "full_name": "Medium Space, 3,001 to 5,000 SQ FT",
     "price": 75000,
     "tiers": null,
     "bullets": [
      "3,001 to 5,000 SQ FT",
      "60 photos",
      "Exterior drone photos included"
     ],
     "duration": null,
     "sort": 2
    },
    {
     "title": "Medium Large Space",
     "full_name": "Medium Large Space, 5,001 to 7,500 SQ FT",
     "price": 110000,
     "tiers": null,
     "bullets": [
      "5,001 to 7,500 SQ FT",
      "75 photos",
      "Exterior drone photos included"
     ],
     "duration": null,
     "sort": 3
    },
    {
     "title": "Large Space",
     "full_name": "Large Space, 7,501 to 10,000 SQ FT",
     "price": 150000,
     "tiers": null,
     "bullets": [
      "7,501 to 10,000 SQ FT",
      "100 photos",
      "Exterior drone photos included"
     ],
     "duration": null,
     "sort": 4
    }
   ],
   "addons": [],
   "note_title": "Above 10,000 SQ FT",
   "note_text": "Contact for custom quote."
  },
  {
   "slug": "business",
   "service": "business",
   "title": "Business Promotional Content",
   "intro": "Photos and video of your business for your website, social media and ads.",
   "sizes": [],
   "cols": 2,
   "sort": 5,
   "packages": [
    {
     "title": "Half Day Visit",
     "full_name": "Half Day Visit",
     "price": 120000,
     "tiers": null,
     "bullets": [
      "Up to 4 hours",
      "Up to 25 edited photos",
      "3 edited videos, up to 1 minute each",
      "Drone photos and video included, if airspace allows"
     ],
     "duration": 240,
     "sort": 1
    },
    {
     "title": "Full Day Visit",
     "full_name": "Full Day Visit",
     "price": 200000,
     "tiers": null,
     "bullets": [
      "4 to 8 hours",
      "Up to 40 edited photos",
      "6 edited videos, up to 1 minute each",
      "Drone photos and video included, if airspace allows"
     ],
     "duration": 480,
     "sort": 2
    }
   ],
   "addons": [],
   "note_title": "Need a custom quote?",
   "note_text": null
  },
  {
   "slug": "construction",
   "service": "construction",
   "title": "Construction Site Progress Media",
   "intro": "12 site visits timed to each visible phase of construction, start to finish.",
   "sizes": [],
   "cols": 2,
   "sort": 6,
   "packages": [
    {
     "title": "Photography Package",
     "full_name": "Photography Package",
     "price": 400000,
     "tiers": null,
     "bullets": [
      "Photos captured from multiple angles during each visit",
      "12 site visits",
      "Drone photos included"
     ],
     "duration": null,
     "sort": 1
    },
    {
     "title": "Photography & Video Package",
     "full_name": "Photography and Video Package",
     "price": 600000,
     "tiers": null,
     "bullets": [
      "Photos and videos captured from multiple angles during each visit",
      "12 site visits",
      "Drone photos and video included"
     ],
     "duration": null,
     "sort": 2
    }
   ],
   "addons": [],
   "note_title": "Need a custom quote?",
   "note_text": null
  },
  {
   "slug": "event-photography",
   "service": "events",
   "title": "Event Photography",
   "intro": "Photo only.",
   "sizes": [],
   "cols": 3,
   "sort": 7,
   "packages": [
    {
     "title": "Up to 2 hours",
     "full_name": "Event Photography, up to 2 hours",
     "price": 55000,
     "tiers": null,
     "bullets": [
      "Up to 100 edited photos",
      "Drone photos included, if airspace allows"
     ],
     "duration": 120,
     "sort": 1
    },
    {
     "title": "2 to 4 hours",
     "full_name": "Event Photography, 2 to 4 hours",
     "price": 90000,
     "tiers": null,
     "bullets": [
      "Up to 150 edited photos",
      "Drone photos included, if airspace allows"
     ],
     "duration": 240,
     "sort": 2
    },
    {
     "title": "4 to 8 hours",
     "full_name": "Event Photography, 4 to 8 hours",
     "price": 160000,
     "tiers": null,
     "bullets": [
      "Up to 300 edited photos",
      "Drone photos included, if airspace allows"
     ],
     "duration": 480,
     "sort": 3
    }
   ],
   "addons": [],
   "note_title": null,
   "note_text": null
  },
  {
   "slug": "event-videography",
   "service": "events",
   "title": "Event Video",
   "intro": "Video only.\nAll packages include up to a 3 minute final edited video set to music.",
   "sizes": [],
   "cols": 3,
   "sort": 8,
   "packages": [
    {
     "title": "Up to 2 hours",
     "full_name": "Event Video, up to 2 hours",
     "price": 80000,
     "tiers": null,
     "bullets": [
      "Up to a 3 minute final edited video",
      "Drone video included, if airspace allows"
     ],
     "duration": 120,
     "sort": 1
    },
    {
     "title": "Up to 4 hours",
     "full_name": "Event Video, up to 4 hours",
     "price": 120000,
     "tiers": null,
     "bullets": [
      "Up to a 3 minute final edited video",
      "Drone video included, if airspace allows"
     ],
     "duration": 240,
     "sort": 2
    },
    {
     "title": "4 to 8 hours",
     "full_name": "Event Video, 4 to 8 hours",
     "price": 200000,
     "tiers": null,
     "bullets": [
      "Up to a 3 minute final edited video",
      "Drone video included, if airspace allows"
     ],
     "duration": 480,
     "sort": 3
    }
   ],
   "addons": [],
   "note_title": null,
   "note_text": null
  },
  {
   "slug": "event-photo-video",
   "service": "events",
   "title": "Event Photo & Video Coverage",
   "intro": "Photo and video together, with a 3 minute edited video set to music.",
   "sizes": [],
   "cols": 2,
   "sort": 9,
   "packages": [
    {
     "title": "Up to 4 hours",
     "full_name": "Event Photo and Video Coverage, up to 4 hours",
     "price": 150000,
     "tiers": null,
     "bullets": [
      "Up to 75 edited photos",
      "3 minute edited video",
      "Drone photos and video included, if airspace allows"
     ],
     "duration": 240,
     "sort": 1
    },
    {
     "title": "4 to 8 hours",
     "full_name": "Event Photo and Video Coverage, 4 to 8 hours",
     "price": 250000,
     "tiers": null,
     "bullets": [
      "Up to 150 edited photos",
      "3 minute edited video",
      "Drone photos and video included, if airspace allows"
     ],
     "duration": 480,
     "sort": 2
    }
   ],
   "addons": [],
   "note_title": null,
   "note_text": null
  },
  {
   "slug": "food",
   "service": "food",
   "title": "Food Photography",
   "intro": "Edited, high resolution dish photos for menus, websites, delivery apps and social media, shot on location at your restaurant.",
   "sizes": [],
   "cols": 3,
   "sort": 10,
   "packages": [
    {
     "title": "10 Menu Items",
     "full_name": "Food Photography, 10 menu items",
     "price": 40000,
     "tiers": null,
     "bullets": [
      "10 dishes photographed",
      "Edited, high resolution photos"
     ],
     "duration": null,
     "sort": 1
    },
    {
     "title": "20 Menu Items",
     "full_name": "Food Photography, 20 menu items",
     "price": 60000,
     "tiers": null,
     "bullets": [
      "20 dishes photographed",
      "Edited, high resolution photos"
     ],
     "duration": null,
     "sort": 2
    },
    {
     "title": "40 Menu Items",
     "full_name": "Food Photography, 40 menu items",
     "price": 100000,
     "tiers": null,
     "bullets": [
      "40 dishes photographed",
      "Edited, high resolution photos"
     ],
     "duration": null,
     "sort": 3
    }
   ],
   "addons": [],
   "note_title": null,
   "note_text": null
  }
 ]
}
JSON, true);
}

function seed(PDO $pdo): void
{
    $data = catalog_data();

    $ins = function (string $table, array $row) use ($pdo): int {
        $cols = array_keys($row);
        $st = $pdo->prepare('INSERT INTO ' . $table . ' (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')');
        $st->execute(array_values($row));
        return (int) $pdo->lastInsertId();
    };

    $serviceIds = [];
    foreach ($data['services'] as $s) {
        $serviceIds[$s['slug']] = $ins('services', [
            'slug' => $s['slug'], 'name' => $s['name'], 'description' => $s['description'], 'image' => $s['image'],
            'duration_minutes' => $s['duration'], 'sort' => $s['sort'], 'active' => 1,
        ]);
    }
    foreach ($data['categories'] as $c) {
        $cid = $ins('categories', [
            'slug' => $c['slug'], 'service_id' => $serviceIds[$c['service']], 'title' => $c['title'], 'intro' => $c['intro'],
            'sizes' => implode("\n", $c['sizes']), 'cols' => $c['cols'], 'sort' => $c['sort'], 'active' => 1,
            'note_title' => $c['note_title'], 'note_text' => $c['note_text'],
        ]);
        foreach ($c['packages'] as $p) {
            $ins('packages', [
                'category_id' => $cid, 'title' => $p['title'], 'full_name' => $p['full_name'], 'price_cents' => $p['price'],
                'tiers' => $p['tiers'] ? implode(',', $p['tiers']) : null, 'bullets' => implode("\n", $p['bullets']),
                'duration_minutes' => $p['duration'], 'sort' => $p['sort'], 'active' => 1,
            ]);
        }
        foreach ($c['addons'] as $a) {
            $ins('addons', [
                'category_id' => $cid, 'name' => $a['name'], 'note' => $a['note'], 'price_cents' => $a['price'],
                'tiers' => $a['tiers'] ? implode(',', $a['tiers']) : null, 'sort' => $a['sort'], 'active' => 1,
            ]);
        }
    }

    // Service areas. The ZIP codes and travel fee amounts come from the client; until
    // they are entered in the admin, no travel fee is added automatically.
    $ins('areas', ['name' => 'Northeast Florida', 'zips' => '', 'fee_cents' => 0, 'sort' => 1, 'active' => 1]);
    $ins('areas', ['name' => 'South Georgia', 'zips' => '', 'fee_cents' => null, 'sort' => 2, 'active' => 1]);
    $ins('areas', ['name' => 'Palm Coast', 'zips' => '', 'fee_cents' => null, 'sort' => 3, 'active' => 1]);

    $hours = ['0' => null, '1' => ['09:00', '17:00'], '2' => ['09:00', '17:00'], '3' => ['09:00', '17:00'],
              '4' => ['09:00', '17:00'], '5' => ['09:00', '17:00'], '6' => ['09:00', '17:00']];
    $defaults = [
        'business_name' => 'Complete Drone Imagery',
        'legal_name' => 'Complete Drone Imagery, LLC',
        'email' => 'media@completedroneimagery.com',
        'notify_email' => 'media@completedroneimagery.com',
        'phone' => '904 674 9984',
        'timezone' => 'America/New_York',
        'hours' => json_encode($hours),
        'slot_minutes' => '30',
        'block_minutes' => '360',
        'buffer_minutes' => '30',
        'lead_hours' => '48',
        'window_days' => '90',
        'area_text' => 'We serve Northeast Florida and can serve other areas for a travel fee.',
        'allow_card' => '1',
        'allow_invoice' => '0',
    ] + PAY_DEFAULTS + [
        'agreement_url' => 'assets/docs/Media-Services-Agreement.pdf',
    ];
    $st = $pdo->prepare('INSERT INTO settings (k, v) VALUES (?, ?)');
    foreach ($defaults as $k => $v) $st->execute([$k, $v]);
}

/* The Resources page's first two documents; crm_start() adds the third and says what each
   is for. Their files came with the website (and are in app/docs for the emails); newer
   ones are added on the admin's Documents page. */
function seed_documents(PDO $pdo): void
{
    $st = $pdo->prepare('INSERT INTO documents (slug, title, description, file_url, sort, updated_at) VALUES (?, ?, ?, ?, ?, ?)');
    foreach ([
        ['media-services-agreement', 'Media Services Agreement', "Sets out the scope of work so we're both clear on what's included. It protects you and us in the unlikely event of a dispute.", 'assets/docs/Media-Services-Agreement.pdf'],
        ['residential-pre-shoot-checklist', 'Residential Pre Shoot Checklist', 'A handy checklist to help homeowners get their home ready for a real estate shoot.', 'assets/docs/Residential-Pre-Shoot-Checklist.pdf'],
    ] as $i => $d) $st->execute([...$d, $i + 1, gmdate('Y-m-d H:i:s')]);
}

/* Version 8, on new and existing databases: the CRM's settings, what each document is for,
   and a contact for everyone who wrote or ordered before. The changed choices are the
   client's, December 28, 2026: orders are paid in full, only residential real estate can
   pay later, bookings need 48 hours' notice (both of the client's documents say so), and
   the new agreement (version 20) replaces the old one. */
function crm_start(PDO $pdo): void
{
    $run = function (string $sql, array $args = []) use ($pdo): PDOStatement { $st = $pdo->prepare($sql); $st->execute($args); return $st; };
    $now = gmdate('Y-m-d H:i:s');
    $get = fn(string $k) => $run('SELECT v FROM settings WHERE k = ?', [$k])->fetchColumn();
    $set = function (string $k, string $v) use ($run, $get): void {
        if ($get($k) === false) $run('INSERT INTO settings (k, v) VALUES (?, ?)', [$k, $v]);
        else $run('UPDATE settings SET v = ? WHERE k = ?', [$v, $k]);
    };
    foreach (CRM_DEFAULTS as $k => $v) if ($get($k) === false) $set($k, $v);
    foreach (['allow_invoice' => '0', 'allow_net30' => '0', 'deposit_percent' => '0'] as $k => $v) $set($k, $v);
    if ((int) $get('lead_hours') === 24) $set('lead_hours', '48');
    // orders and invoices from before get no automatic emails; the owner can still send them by hand
    $set('crm_since', $now);

    // documents: what each is for. An agreement uploaded before stays, privately, beside the new one.
    $run("UPDATE documents SET purposes = 'resources', section = 'Documents'");
    $old = $run("SELECT id, size_bytes FROM documents WHERE slug = 'media-services-agreement'")->fetch(PDO::FETCH_ASSOC);
    if ($old && (int) $old['size_bytes'] > 0) {
        $run("INSERT INTO documents (slug, title, description, file_name, mime, size_bytes, data, version, sort, active, purposes, updated_at)
              SELECT 'media-services-agreement-before-2027', 'Media Services Agreement, earlier version', 'Replaced by version 20 in December 2026.', file_name, mime, size_bytes, data, version, 90, 1, 'internal', ? FROM documents WHERE id = ?", [$now, (int) $old['id']]);
        $run('UPDATE documents SET file_name = NULL, mime = NULL, size_bytes = 0, data = NULL, version = version + 1 WHERE id = ?', [(int) $old['id']]);
    }
    if ($run("SELECT id FROM documents WHERE slug = 'creative-process'")->fetchColumn() === false) {
        $run('INSERT INTO documents (slug, title, description, file_url, sort, active, updated_at) VALUES (?, ?, ?, ?, 1, 1, ?)', ['creative-process', 'Our Creative Process',
            'What to expect when you work with us, in nine steps, from choosing your service to receiving your finished media.', 'assets/docs/Creative-Process.pdf', $now]);
    }
    foreach ([
        // slug => section, purposes, services, audience, attached to, order
        'creative-process' => ['Before you book', 'resources,attachment', '', 'new', 'booking_confirmation', 1],
        'media-services-agreement' => ['Before you book', 'resources,agreement', '', 'all', '', 2],
        'residential-pre-shoot-checklist' => ['Before your shoot', 'resources,preshoot', 'residential', 'all', '', 3],
    ] as $slug => $d) $run('UPDATE documents SET section = ?, purposes = ?, services = ?, audience = ?, attach_to = ?, sort = ? WHERE slug = ?', [...$d, $slug]);

    // inquiries: the new statuses, and one contact per email address
    $run("UPDATE inquiries SET status = 'contacted' WHERE status = 'replied'");
    $run("UPDATE inquiries SET status = 'closed' WHERE status = 'archived'");
    $people = [];
    foreach (['inquiry' => 'SELECT id, name, email, phone, NULL AS company, created_at FROM inquiries', 'order' => 'SELECT id, name, email, phone, company, created_at FROM bookings'] as $from => $sql) {
        foreach ($run($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) $people[strtolower(trim((string) $r['email']))][] = $r + ['from' => $from];
    }
    foreach ($people as $email => $list) {
        if ($email === '') continue;
        usort($list, fn($a, $b) => strcmp($a['created_at'], $b['created_at']));
        $c = ['phone' => null, 'company' => null];
        foreach ($list as $r) { $c['name'] = $r['name']; foreach (['phone', 'company'] as $k) if ((string) $r[$k] !== '') $c[$k] = $r[$k]; }
        $run('INSERT INTO contacts (email, name, phone, company, source, created_at, last_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$email, $c['name'], $c['phone'], $c['company'], $list[0]['from'], $list[0]['created_at'], end($list)['created_at'], $now]);
        $id = (int) $run('SELECT id FROM contacts WHERE email = ?', [$email])->fetchColumn();
        $run('UPDATE inquiries SET contact_id = ? WHERE LOWER(email) = ?', [$id, $email]);
        $run('UPDATE bookings SET contact_id = ? WHERE LOWER(email) = ?', [$id, $email]);
    }
}

/* Version 11, on new and existing databases: web development with its three packages, the
   agreement and the process for it, and its settings. The prices, the monthly maintenance
   and what is included are the client's, December 18, 2026. */
function web_start(PDO $pdo): void
{
    $run = function (string $sql, array $args = []) use ($pdo): PDOStatement { $st = $pdo->prepare($sql); $st->execute($args); return $st; };
    foreach (WEB_DEFAULTS as $k => $v) {
        if ($run('SELECT v FROM settings WHERE k = ?', [$k])->fetchColumn() === false) $run('INSERT INTO settings (k, v) VALUES (?, ?)', [$k, $v]);
    }
    if ($run("SELECT id FROM services WHERE slug = 'web-development'")->fetchColumn() === false) {
        $sort = 1 + (int) $run('SELECT MAX(sort) FROM services')->fetchColumn();
        $run('INSERT INTO services (slug, name, description, image, duration_minutes, sort, active, kind) VALUES (?, ?, ?, ?, 30, ?, 1, ?)', ['web-development', 'Web development',
            'Custom websites, online stores and web apps, from a five page site to a full web app.', 'assets/img/web/showcase/store-06.webp', $sort, 'web']);
        $sid = (int) $run("SELECT id FROM services WHERE slug = 'web-development'")->fetchColumn();
        $run('INSERT INTO categories (slug, service_id, title, intro, sizes, cols, sort, active) VALUES (?, ?, ?, ?, ?, 3, ?, 1)', ['web-development', $sid, 'Web Development',
            'Custom websites, online stores and web apps, from a five page site to a full web app. Each package has optional monthly maintenance once your site is live.', '',
            1 + (int) $run('SELECT MAX(sort) FROM categories')->fetchColumn()]);
        $cid = (int) $run("SELECT id FROM categories WHERE slug = 'web-development'")->fetchColumn();
        foreach ([
            ['Stand Out', 300000, 10000, ['5 to 10 pages: home, about, services, contact and more', 'Custom responsive design, mobile friendly', 'Contact form and basic SEO setup',
                'Simple CMS for editing text and images', 'Timeline: 3 to 6 weeks']],
            ['Blow Them Away', 800000, 25000, ['11 to 20 pages with custom layouts', 'Blog or resource section, full CMS', 'Integrations: CRM, email marketing, payments, booking',
                'Animations, advanced SEO and analytics setup', 'Performance and accessibility optimization', 'Timeline: 2 to 4 months']],
            ['Out of This World', 1500000, 50000, ['Custom web app features: user accounts, dashboards, portals', 'Ecommerce with custom checkout or inventory logic', 'Complex API integrations and a custom backend',
                'Advanced animations, 3D and interactive elements', 'Multi language, security hardening and load testing', 'Ongoing support and maintenance plan', 'Timeline: 4 to 6 months or more']],
        ] as $i => [$title, $price, $monthly, $bullets]) {
            $run('INSERT INTO packages (category_id, title, full_name, price_cents, bullets, sort, active, starting_at, monthly_cents) VALUES (?, ?, ?, ?, ?, ?, 1, 1, ?)',
                [$cid, $title, $title . ' website', $price, implode("\n", $bullets), $i + 1, $monthly]);
        }
    }
    foreach ([
        // both are read on the order page only; the process also goes out with the confirmation
        ['web-development-agreement', 'Web development agreement', 'Sets out the work, the price and the payments for a website, so we\'re both clear on what\'s included.', 'assets/docs/Web-Development-Agreement.pdf', 'agreement', 'all', '', 5],
        ['web-development-process', 'Our web development process', 'What to expect when we build your website, in nine steps, from choosing your package to your launch.', 'assets/docs/Web-Development-Process.pdf', 'attachment', 'new', 'booking_confirmation', 6],
    ] as [$slug, $title, $about, $file, $use, $who, $to, $sort]) {
        if ($run('SELECT id FROM documents WHERE slug = ?', [$slug])->fetchColumn() !== false) continue;
        $run('INSERT INTO documents (slug, title, description, file_url, sort, active, section, purposes, services, audience, attach_to, updated_at) VALUES (?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?)',
            [$slug, $title, $about, $file, $sort, 'Before you book', $use, 'web-development', $who, $to, gmdate('Y-m-d H:i:s')]);
    }
}

/* Takes aerials out of the packages already in a database and adds them as an add on
   (client's changes, December 2026). Only the exact words from the price sheet are
   changed, so anything edited in the admin stays as it is. */
function catalog_drop_aerials(PDO $pdo): void
{
    $run = fn(string $sql, array $args) => $pdo->prepare($sql)->execute($args);
    foreach ([
        'residential' => ['Photos, aerials, twilight shots, virtual tours and floor plans that help listings stand out.', 'Photos, twilight shots, virtual tours and floor plans that help listings stand out.'],
        'commercial' => ['Aerials, exteriors and interiors for offices, retail, restaurants and multiunit sites.', 'Exteriors and interiors for offices, retail, restaurants and multiunit sites.'],
        'construction' => ['Repeat aerials from the same vantage points, so you can watch the build move forward.', 'Repeat photos from the same vantage points, so you can watch the build move forward.'],
        'events' => ['Festivals, races, galas and community days, covered from the ground and the air.', 'Festivals, races, galas and community days, covered from start to finish.'],
    ] as $slug => [$old, $new]) $run('UPDATE services SET description = ? WHERE slug = ? AND description = ?', [$new, $slug, $old]);

    $words = [
        ' Includes aerial video.' => '', ' Includes aerial media.' => '', ' Includes drone if airspace allows.' => '',
        'Video only, with aerial footage.' => 'Video only.', 'with aerial footage and a 3 minute' => 'with a 3 minute',
    ];
    foreach ($pdo->query('SELECT id, intro FROM categories')->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $new = strtr((string) $c['intro'], $words);
        if ($new !== (string) $c['intro']) $run('UPDATE categories SET intro = ? WHERE id = ?', [$new, (int) $c['id']]);
    }
    $lines = ['Drone Photos' => null, 'Drone if airspace allows' => null, 'Aerial and land photos' => 'Photos of every visit', 'Aerial video' => 'Video'];
    foreach ($pdo->query('SELECT id, bullets FROM packages')->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $out = [];
        foreach (explode("\n", (string) $p['bullets']) as $l) {
            $l = trim($l);
            if (array_key_exists($l, $lines)) $l = (string) $lines[$l];
            if ($l !== '') $out[] = $l;
        }
        $new = implode("\n", $out);
        if ($new !== (string) $p['bullets']) $run('UPDATE packages SET bullets = ? WHERE id = ?', [$new, (int) $p['id']]);
    }
    foreach (catalog_data()['categories'] as $c) {
        foreach ($c['addons'] as $a) {
            if ($a['name'] !== 'Aerial Photos and Video') continue;
            $st = $pdo->prepare('SELECT id FROM categories WHERE slug = ?');
            $st->execute([$c['slug']]);
            $cid = $st->fetchColumn();
            if ($cid === false) continue;
            $st = $pdo->prepare('SELECT id FROM addons WHERE category_id = ? AND name = ?');
            $st->execute([(int) $cid, $a['name']]);
            if ($st->fetchColumn() !== false) continue;
            $run('INSERT INTO addons (category_id, name, note, price_cents, tiers, sort, active) VALUES (?, ?, ?, NULL, NULL, ?, 1)', [(int) $cid, $a['name'], $a['note'], $a['sort']]);
        }
    }
}

/* Version 12, the client's changes of December 29, 2026: no aerial add on for events,
   construction and business (drone photos are part of the event photography packages),
   clearer lines in the construction packages, a custom quote box under construction and
   business, no bank transfers (Pay by bank stays), and the new line about travel. The add
   ons are hidden, not deleted, so past bookings keep their links; edited lines, boxes and
   notes stay. */
function catalog_december_29(PDO $pdo): void
{
    $all = function (string $sql, array $args = []) use ($pdo): PDOStatement { $st = $pdo->prepare($sql); $st->execute($args); return $st; };
    $all("UPDATE addons SET active = 0 WHERE name = 'Aerial Photos and Video' AND category_id IN
        (SELECT id FROM categories WHERE slug IN ('construction', 'business', 'event-photography', 'event-videography', 'event-photo-video'))");
    $all("UPDATE categories SET note_title = 'Need a custom quote?' WHERE slug IN ('construction', 'business') AND COALESCE(note_title, '') = ''");
    $all("UPDATE settings SET v = '0' WHERE k = 'allow_transfer'");
    $all("UPDATE settings SET v = ? WHERE k = 'area_text' AND v = ?", ['We serve Northeast Florida and can serve other areas for a travel fee.', 'Serving Northeast Florida. South Georgia, Palm Coast and locations farther out include a travel fee.']);
    foreach ($all("SELECT p.id, p.bullets FROM packages p JOIN categories c ON c.id = p.category_id WHERE c.slug = 'construction'")->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $new = strtr("\n" . $p['bullets'] . "\n", [
            "\nPhotos of every visit\nNo video\n" => "\nPhotos captured from multiple angles during each visit\n",
            "\nPhotos of every visit\nVideo\n" => "\nPhotos and videos captured from multiple angles during each visit\n",
        ]);
        if (trim($new) !== trim((string) $p['bullets'])) $all('UPDATE packages SET bullets = ? WHERE id = ?', [trim($new), (int) $p['id']]);
    }
}

/* Web development and construction progress aren't one day services, so they're ordered
   without a date and time (the client's change, December 30, 2026). */
function services_without_dates(PDO $pdo): void
{
    $pdo->exec("UPDATE services SET timed = 0 WHERE slug IN ('web-development', 'construction')");
}

/* The client's booking rules, December 30, 2026: when each package can start and how long
   it blocks the calendar in hours, setup and drive time included. 24 is the entire day.
   Packages with sizes have one for each size, in the order of the sizes. */
function booking_rules(): array
{
    $sports = [[9, 19, 5]];
    return [
        'real-estate' => [
            'Essentials Package' => [[9, 15, 4], [9, 14, 5], [9, 13, 6], [9, 12, 24]],
            'Premium Package' => [[9, 15, 5], [9, 14, 6], [9, 13, 24], [9, 12, 24]],
        ],
        'commercial' => ['Small Space' => [[9, 14, 4]], 'Medium Space' => [[9, 13, 5]], 'Medium Large Space' => [[9, 12, 6]], 'Large Space' => [[9, 12, 24]]],
        'event-photography' => ['Up to 2 hours' => [[9, 22, 4]], '2 to 4 hours' => [[9, 22, 6]], '4 to 8 hours' => [[9, 18, 24]]],
        // "Up to 2 hours" ($800) and the two Event Photo & Video packages have none yet: the
        // client hasn't said how long they block the calendar, so the general rules count
        'event-videography' => ['Up to 4 hours' => [[9, 20, 6]], '4 to 8 hours' => [[9, 18, 24]]],
        'business' => ['Half Day Visit' => [[9, 18, 6]], 'Full Day Visit' => [[9, 14, 24]]],
        'food' => ['10 Menu Items' => [[9, 18, 4]], '20 Menu Items' => [[9, 18, 5]], '40 Menu Items' => [[9, 16, 24]]],
        'headshots' => ['Individual Session' => [[9, 15, 3]], 'Small Group Session' => [[9, 14, 4]], 'Medium Group Session' => [[9, 13, 5]], 'Large Group Session' => [[9, 12, 24]]],
        'sports' => ['Individual Athlete Highlight Reel' => $sports, 'Individual Athlete Highlight Media Package' => $sports, 'Team Highlight Reel' => $sports, 'Team Highlight Media Package' => $sports],
    ];
}

/* Puts them on the packages, and the right block on orders that are still to come. */
function booking_rules_start(PDO $pdo): void
{
    $all = function (string $sql, array $args = []) use ($pdo): PDOStatement { $st = $pdo->prepare($sql); $st->execute($args); return $st; };
    foreach (booking_rules() as $slug => $packages) {
        $cat = $all('SELECT id, sizes FROM categories WHERE slug = ?', [$slug])->fetch(PDO::FETCH_ASSOC);
        if (!$cat) continue;
        $sizes = array_values(array_filter(array_map('trim', explode("\n", (string) $cat['sizes'])), fn($l) => $l !== ''));
        foreach ($packages as $title => $rules) {
            if (count($rules) > 1 && count($rules) !== count($sizes)) continue; // the sizes were changed: the owner sets them
            $rules = array_map(fn($r) => [sprintf('%02d:00', $r[0]), sprintf('%02d:00', $r[1]), 60 * $r[2]], $rules);
            foreach ($all('SELECT id FROM packages WHERE category_id = ? AND title = ?', [(int) $cat['id'], $title])->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $all('UPDATE packages SET book_rules = ? WHERE id = ?', [json_encode($rules), (int) $id]);
                foreach ($rules as $i => $r) {
                    $all("UPDATE bookings SET block_minutes = ? WHERE package_id = ? AND status IN ('pending', 'confirmed')" . (count($rules) > 1 ? ' AND size_label = ?' : ''),
                        count($rules) > 1 ? [$r[2], (int) $id, $sizes[$i]] : [$r[2], (int) $id]);
                }
            }
        }
    }
}

/* The second part of version 12, the client's changes of December 30, 2026: drone coverage
   is part of the packages instead of an add on, at the same prices; a video package for
   events up to 2 hours; and services without a date. Packages whose lines were edited keep
   them and get the drone line at the end, unless it's there already. The add ons are
   hidden, not deleted, so past bookings keep their links. */
function catalog_december_30(PDO $pdo): void
{
    $all = function (string $sql, array $args = []) use ($pdo): PDOStatement { $st = $pdo->prepare($sql); $st->execute($args); return $st; };
    services_without_dates($pdo);
    $all("UPDATE addons SET active = 0 WHERE name IN ('Aerial Photos and Video', 'Exterior Drone Photos')");

    // the new name first, so the packages below are found by the price sheet's words
    $all("UPDATE categories SET title = 'Event Video' WHERE slug = 'event-videography' AND title = 'Event Videography'");
    foreach (['up to 4 hours', '4 to 8 hours'] as $long) $all('UPDATE packages SET full_name = ? WHERE full_name = ?', ['Event Video, ' . $long, 'Event Videography, ' . $long]);
    $all('UPDATE categories SET intro = ? WHERE slug = ? AND intro = ?', ['Interior and exterior ground photos plus exterior drone photos for listings, leasing and marketing, delivered in an online gallery. Video available on request.',
        'commercial', 'Interior and exterior ground photos for listings, leasing and marketing, delivered in an online gallery. Video available on request.']);
    foreach (['commercial' => ['Exteriors and interiors for offices, retail, restaurants and multiunit sites.', 'Exteriors, interiors and drone photos for offices, retail, restaurants and multiunit sites.'],
        'residential' => ['Photos, twilight shots, virtual tours and floor plans that help listings stand out.', 'Photos, drone photos, twilight shots, virtual tours and floor plans that help listings stand out.'],
    ] as $slug => [$old, $new]) $all('UPDATE services SET description = ? WHERE slug = ? AND description = ?', [$new, $slug, $old]);

    foreach (catalog_data()['categories'] as $c) {
        $cid = $all('SELECT id FROM categories WHERE slug = ?', [$c['slug']])->fetchColumn();
        if ($cid === false) continue;
        foreach ($c['packages'] as $p) {
            $drone = array_values(preg_grep('/drone/i', $p['bullets']))[0] ?? null;
            if ($drone === null) continue;
            $have = $all('SELECT id, bullets FROM packages WHERE category_id = ? AND title = ? ORDER BY active DESC, id LIMIT 1', [(int) $cid, $p['title']])->fetch(PDO::FETCH_ASSOC);
            if (!$have) {
                if ($c['slug'] !== 'event-videography' || $p['title'] !== 'Up to 2 hours') continue; // the owner took it away
                $all('UPDATE packages SET sort = sort + 1 WHERE category_id = ?', [(int) $cid]);
                $all('UPDATE categories SET cols = 3 WHERE id = ?', [(int) $cid]);
                $all('INSERT INTO packages (category_id, title, full_name, price_cents, bullets, duration_minutes, sort, active) VALUES (?, ?, ?, ?, ?, ?, 1, 1)',
                    [(int) $cid, $p['title'], $p['full_name'], $p['price'], implode("\n", $p['bullets']), $p['duration']]);
                continue;
            }
            if (preg_match('/drone|aerial/i', (string) $have['bullets'])) continue;
            $lines = array_values(array_filter(array_map('trim', explode("\n", (string) $have['bullets'])), fn($l) => $l !== ''));
            $all('UPDATE packages SET bullets = ? WHERE id = ?', [implode("\n", $lines === array_values(array_diff($p['bullets'], [$drone])) ? $p['bullets'] : [...$lines, $drone]), (int) $have['id']]);
        }
    }
}

/* Version 16: the Premium Package has the 4K Listing Video and the AI Generated Video in
   it, so neither is an add on for it (the client, January 1, 2027). Both stay add ons for
   the other packages. */
function catalog_included(PDO $pdo): void
{
    $find = $pdo->prepare("SELECT p.id, p.category_id, p.bullets FROM packages p JOIN categories c ON c.id = p.category_id WHERE c.slug = 'real-estate' AND p.title = 'Premium Package'");
    $find->execute();
    foreach ($find->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $adds = $pdo->prepare('SELECT id, name FROM addons WHERE category_id = ? ORDER BY sort, id');
        $adds->execute([(int) $p['category_id']]);
        $ids = [];
        foreach ($adds->fetchAll(PDO::FETCH_ASSOC) as $a) {
            if (in_array($a['name'], ['4K Listing Video', 'AI Generated Video'], true)) $ids[] = (int) $a['id'];
        }
        $pdo->prepare('UPDATE packages SET included_addons = ? WHERE id = ?')->execute([implode(',', $ids), (int) $p['id']]);
    }
}

/* Version 16, the documents the client sent on January 1, 2027: the Privacy Policy and a
   Client Guide for each service. They are on the Client Resources page, and each guide goes
   out with the booking confirmation of its own service. There is none for web development. */
function documents_january(PDO $pdo): void
{
    $run = function (string $sql, array $args = []) use ($pdo): PDOStatement { $st = $pdo->prepare($sql); $st->execute($args); return $st; };
    $guide = ['Client guides', 'resources,attachment', 'booking_confirmation'];
    foreach ([
        ['privacy-policy', 'Privacy Policy', 'How we collect, use, store, share and protect your personal information and your media.', 'Privacy-Policy', '', ['Before you book', 'resources', '']],
        ['residential-guide', 'Residential Real Estate Media Client Guide', 'How to get the home ready, give us access and plan amenity photos.', 'Residential-Real-Estate-Media-Client-Guide', 'residential', $guide],
        ['commercial-guide', 'Commercial Real Estate Media Client Guide', 'How to get the building ready, arrange access and let tenants and staff know.', 'Commercial-Real-Estate-Media-Client-Guide', 'commercial', $guide],
        ['construction-guide', 'Construction Site Progress Media Client Guide', 'Site visits, access and safety, and how we keep the same angles each time.', 'Construction-Site-Progress-Media-Client-Guide', 'construction', $guide],
        ['events-guide', 'Event Media Coverage Client Guide', 'What to share with us first: your schedule, parking, check in and guests on camera.', 'Event-Media-Coverage-Client-Guide', 'events', $guide],
        ['sports-guide', 'Sports Media Coverage Client Guide', 'Venue access, lighting and weather, and consent for minor athletes.', 'Sports-Media-Coverage-Client-Guide', 'sports', $guide],
        ['business-guide', 'Business Promotional Media Client Guide', 'How to prepare your message, your space, your team and your branding.', 'Business-Promotional-Media-Client-Guide', 'business', $guide],
        ['food-guide', 'Food Photography Client Guide', 'How to prepare your dishes, plates and timing for the shoot.', 'Food-Photography-Client-Guide', 'food', $guide],
        ['headshots-guide', 'Professional Headshots Client Guide', 'What to wear, how to get camera ready and where we can meet.', 'Professional-Headshots-Client-Guide', 'headshots', $guide],
    ] as $i => [$slug, $title, $about, $file, $service, [$section, $use, $to]]) {
        if ($run('SELECT id FROM documents WHERE slug = ?', [$slug])->fetchColumn() !== false) continue;
        $run('INSERT INTO documents (slug, title, description, file_url, sort, active, section, purposes, services, audience, attach_to, updated_at) VALUES (?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?)',
            [$slug, $title, $about, 'assets/docs/' . $file . '.pdf', $i ? 9 + $i : 3, $section, $use, $service, 'all', $to, gmdate('Y-m-d H:i:s')]);
    }
    $run("UPDATE documents SET sort = 30 WHERE slug = 'residential-pre-shoot-checklist' AND sort = 3"); // after the guides
    $run("UPDATE documents SET description = ? WHERE slug = 'creative-process' AND description = ?", [
        'What to expect when you work with us, in nine steps, from choosing your service to receiving your finished media within 3–5 business days.',
        'What to expect when you work with us, in nine steps, from choosing your service to receiving your finished media.']);
}

/* Version 17, January 1, 2027: document titles written like titles, as the client asked. They
   are read on the Client Resources page and in the confirmation email. A title that was
   changed in the admin stays. */
function document_titles(PDO $pdo): void
{
    $st = $pdo->prepare('UPDATE documents SET title = ?, updated_at = ? WHERE slug = ? AND title = ?');
    foreach ([
        'creative-process' => ['Our creative process', 'Our Creative Process'],
        'media-services-agreement' => ['Media services agreement', 'Media Services Agreement'],
        'media-services-agreement-before-2027' => ['Media services agreement, earlier version', 'Media Services Agreement, earlier version'],
        'residential-guide' => ['Residential real estate media client guide', 'Residential Real Estate Media Client Guide'],
        'commercial-guide' => ['Commercial real estate media client guide', 'Commercial Real Estate Media Client Guide'],
        'construction-guide' => ['Construction site progress media client guide', 'Construction Site Progress Media Client Guide'],
        'events-guide' => ['Event media coverage client guide', 'Event Media Coverage Client Guide'],
        'sports-guide' => ['Sports media coverage client guide', 'Sports Media Coverage Client Guide'],
        'business-guide' => ['Business promotional media client guide', 'Business Promotional Media Client Guide'],
        'food-guide' => ['Food photography client guide', 'Food Photography Client Guide'],
        'headshots-guide' => ['Professional headshots client guide', 'Professional Headshots Client Guide'],
        'residential-pre-shoot-checklist' => ['Residential pre shoot checklist', 'Residential Pre Shoot Checklist'],
    ] as $slug => [$old, $new]) $st->execute([$new, gmdate('Y-m-d H:i:s'), $slug, $old]);
}

/* Brings the prices already in a database up to the price sheet above. Categories are
   matched by slug, packages by title and add ons by name within their category. New
   ones are added; ones no longer on the sheet are hidden, not deleted, so past bookings
   keep their links. Settings, services and areas are left as they are. */
function catalog_sync(PDO $pdo): void
{
    $data = catalog_data();
    $one = function (string $sql, array $args) use ($pdo) {
        $st = $pdo->prepare($sql);
        $st->execute($args);
        return $st->fetchColumn();
    };
    $run = function (string $sql, array $args) use ($pdo): void {
        $pdo->prepare($sql)->execute($args);
    };
    $upsert = function (string $table, string $match, int $cid, string $key, array $row) use ($one, $run, $pdo): int {
        $id = $one('SELECT id FROM ' . $table . ' WHERE category_id = ? AND ' . $match . ' = ? ORDER BY active DESC, id LIMIT 1', [$cid, $key]);
        $row['active'] = 1;
        if ($id === false) {
            $row = ['category_id' => $cid, $match => $key] + $row;
            $cols = array_keys($row);
            $run('INSERT INTO ' . $table . ' (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')', array_values($row));
            return (int) $pdo->lastInsertId();
        }
        $run('UPDATE ' . $table . ' SET ' . implode(', ', array_map(fn ($c) => $c . ' = ?', array_keys($row))) . ' WHERE id = ?', [...array_values($row), (int) $id]);
        return (int) $id;
    };
    $hideRest = function (string $table, int $cid, array $keep) use ($run): void {
        $sql = 'UPDATE ' . $table . ' SET active = 0 WHERE category_id = ?';
        if ($keep) $sql .= ' AND id NOT IN (' . implode(', ', array_fill(0, count($keep), '?')) . ')';
        $run($sql, [$cid, ...$keep]);
    };

    foreach ($data['categories'] as $c) {
        $sid = $one('SELECT id FROM services WHERE slug = ?', [$c['service']]);
        if ($sid === false) continue;
        $cat = [
            'title' => $c['title'], 'intro' => $c['intro'], 'sizes' => implode("\n", $c['sizes']), 'cols' => $c['cols'],
            'note_title' => $c['note_title'], 'note_text' => $c['note_text'],
        ];
        $cid = $one('SELECT id FROM categories WHERE slug = ?', [$c['slug']]);
        if ($cid === false) {
            $row = ['slug' => $c['slug'], 'service_id' => (int) $sid, 'sort' => $c['sort'], 'active' => 1] + $cat;
            $cols = array_keys($row);
            $run('INSERT INTO categories (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')', array_values($row));
            $cid = (int) $pdo->lastInsertId();
        } else {
            $cid = (int) $cid;
            $run('UPDATE categories SET ' . implode(', ', array_map(fn ($k) => $k . ' = ?', array_keys($cat))) . ' WHERE id = ?', [...array_values($cat), $cid]);
        }

        $keep = [];
        foreach ($c['packages'] as $p) {
            $keep[] = $upsert('packages', 'title', $cid, $p['title'], [
                'full_name' => $p['full_name'], 'price_cents' => $p['price'], 'tiers' => $p['tiers'] ? implode(',', $p['tiers']) : null,
                'bullets' => implode("\n", $p['bullets']), 'duration_minutes' => $p['duration'], 'sort' => $p['sort'],
            ]);
        }
        $hideRest('packages', $cid, $keep);

        $keep = [];
        foreach ($c['addons'] as $a) {
            $keep[] = $upsert('addons', 'name', $cid, $a['name'], [
                'note' => $a['note'], 'price_cents' => $a['price'], 'tiers' => $a['tiers'] ? implode(',', $a['tiers']) : null, 'sort' => $a['sort'],
            ]);
        }
        $hideRest('addons', $cid, $keep);
    }
}
