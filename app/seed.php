<?php
/* First contents of the database: the services, packages, prices and add ons from the
   client's price sheet, plus default settings. After the first run, everything here is
   edited in the admin; catalog_sync() brings an existing database up to a new price
   sheet once (see SCHEMA_VERSION in db.php). */
defined('CDI') || exit;

/* The price sheet (December 2026), with aerials taken out of every package: they are an
   add on, asked for and paid separately. Money is in cents. */
function catalog_data(): array
{
    return json_decode(<<<'JSON'
{
 "services": [
  {
   "slug": "residential",
   "name": "Residential real estate",
   "description": "Photos, twilight shots, virtual tours and floor plans that help listings stand out.",
   "image": "assets/photos/2026/11/CDI02313_twilight_f06bf0a8",
   "duration": 120,
   "sort": 1
  },
  {
   "slug": "commercial",
   "name": "Commercial real estate",
   "description": "Exteriors and interiors for offices, retail, restaurants and multiunit sites.",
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
      "Zillow Virtual Tour",
      "Floor Plan",
      "1 Virtual Twilight Photo"
     ],
     "duration": null,
     "dark": 0,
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
      "Zillow Virtual Tour",
      "Floor Plan",
      "2 Virtual Twilight Photos",
      "1 4K Listing Video (Horizontal or Vertical)",
      "1 AI Generated Video Using Best HDR Photos"
     ],
     "duration": null,
     "dark": 1,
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
    },
    {
     "name": "Aerial Photos and Video",
     "note": "Asked for separately, priced for your project",
     "price": null,
     "tiers": null,
     "sort": 8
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
      "Highlight video up to 2 minutes"
     ],
     "duration": null,
     "dark": 0,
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
      "Up to 10 edited photos"
     ],
     "duration": null,
     "dark": 1,
     "sort": 2
    },
    {
     "title": "Team Highlight Reel",
     "full_name": "Team Highlight Reel",
     "price": 50000,
     "tiers": null,
     "bullets": [
      "1 game, up to 3 hours",
      "Highlight video up to 2 minutes"
     ],
     "duration": null,
     "dark": 0,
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
      "Up to 40 edited photos"
     ],
     "duration": null,
     "dark": 1,
     "sort": 4
    }
   ],
   "addons": [
    {
     "name": "Aerial Photos and Video",
     "note": "Asked for separately, priced for your project",
     "price": null,
     "tiers": null,
     "sort": 1
    }
   ],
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
     "dark": 0,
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
     "dark": 0,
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
     "dark": 0,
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
     "dark": 1,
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
   "intro": "Interior and exterior ground photos for listings, leasing and marketing, delivered in an online gallery. Video available on request.",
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
      "50 photos"
     ],
     "duration": null,
     "dark": 0,
     "sort": 1
    },
    {
     "title": "Medium Space",
     "full_name": "Medium Space, 3,001 to 5,000 SQ FT",
     "price": 75000,
     "tiers": null,
     "bullets": [
      "3,001 to 5,000 SQ FT",
      "60 photos"
     ],
     "duration": null,
     "dark": 0,
     "sort": 2
    },
    {
     "title": "Medium Large Space",
     "full_name": "Medium Large Space, 5,001 to 7,500 SQ FT",
     "price": 110000,
     "tiers": null,
     "bullets": [
      "5,001 to 7,500 SQ FT",
      "75 photos"
     ],
     "duration": null,
     "dark": 0,
     "sort": 3
    },
    {
     "title": "Large Space",
     "full_name": "Large Space, 7,501 to 10,000 SQ FT",
     "price": 150000,
     "tiers": null,
     "bullets": [
      "7,501 to 10,000 SQ FT",
      "100 photos"
     ],
     "duration": null,
     "dark": 1,
     "sort": 4
    }
   ],
   "addons": [
    {
     "name": "Exterior Drone Photos",
     "note": null,
     "price": 20000,
     "tiers": null,
     "sort": 1
    }
   ],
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
      "3 edited videos, up to 1 minute each"
     ],
     "duration": 240,
     "dark": 0,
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
      "6 edited videos, up to 1 minute each"
     ],
     "duration": 480,
     "dark": 1,
     "sort": 2
    }
   ],
   "addons": [
    {
     "name": "Aerial Photos and Video",
     "note": "Asked for separately, priced for your project",
     "price": null,
     "tiers": null,
     "sort": 1
    }
   ],
   "note_title": null,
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
      "Photos of every visit",
      "No video",
      "12 site visits"
     ],
     "duration": null,
     "dark": 0,
     "sort": 1
    },
    {
     "title": "Photography & Video Package",
     "full_name": "Photography and Video Package",
     "price": 600000,
     "tiers": null,
     "bullets": [
      "Photos of every visit",
      "Video",
      "12 site visits"
     ],
     "duration": null,
     "dark": 1,
     "sort": 2
    }
   ],
   "addons": [
    {
     "name": "Aerial Photos and Video",
     "note": "Asked for separately, priced for your project",
     "price": null,
     "tiers": null,
     "sort": 1
    }
   ],
   "note_title": null,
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
      "Up to 100 edited photos"
     ],
     "duration": 120,
     "dark": 0,
     "sort": 1
    },
    {
     "title": "2 to 4 hours",
     "full_name": "Event Photography, 2 to 4 hours",
     "price": 90000,
     "tiers": null,
     "bullets": [
      "Up to 150 edited photos"
     ],
     "duration": 240,
     "dark": 0,
     "sort": 2
    },
    {
     "title": "4 to 8 hours",
     "full_name": "Event Photography, 4 to 8 hours",
     "price": 160000,
     "tiers": null,
     "bullets": [
      "Up to 300 edited photos"
     ],
     "duration": 480,
     "dark": 1,
     "sort": 3
    }
   ],
   "addons": [
    {
     "name": "Aerial Photos and Video",
     "note": "Asked for separately, priced for your project",
     "price": null,
     "tiers": null,
     "sort": 1
    }
   ],
   "note_title": null,
   "note_text": null
  },
  {
   "slug": "event-videography",
   "service": "events",
   "title": "Event Videography",
   "intro": "Video only.\nAll packages include up to a 3 minute final edited video set to music.",
   "sizes": [],
   "cols": 2,
   "sort": 8,
   "packages": [
    {
     "title": "Up to 4 hours",
     "full_name": "Event Videography, up to 4 hours",
     "price": 120000,
     "tiers": null,
     "bullets": [
      "Up to a 3 minute final edited video"
     ],
     "duration": 240,
     "dark": 0,
     "sort": 1
    },
    {
     "title": "4 to 8 hours",
     "full_name": "Event Videography, 4 to 8 hours",
     "price": 200000,
     "tiers": null,
     "bullets": [
      "Up to a 3 minute final edited video"
     ],
     "duration": 480,
     "dark": 1,
     "sort": 2
    }
   ],
   "addons": [
    {
     "name": "Aerial Photos and Video",
     "note": "Asked for separately, priced for your project",
     "price": null,
     "tiers": null,
     "sort": 1
    }
   ],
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
      "3 minute edited video"
     ],
     "duration": 240,
     "dark": 0,
     "sort": 1
    },
    {
     "title": "4 to 8 hours",
     "full_name": "Event Photo and Video Coverage, 4 to 8 hours",
     "price": 250000,
     "tiers": null,
     "bullets": [
      "Up to 150 edited photos",
      "3 minute edited video"
     ],
     "duration": 480,
     "dark": 1,
     "sort": 2
    }
   ],
   "addons": [
    {
     "name": "Aerial Photos and Video",
     "note": "Asked for separately, priced for your project",
     "price": null,
     "tiers": null,
     "sort": 1
    }
   ],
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
     "dark": 0,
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
     "dark": 0,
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
     "dark": 1,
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
                'duration_minutes' => $p['duration'], 'dark' => $p['dark'], 'sort' => $p['sort'], 'active' => 1,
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
        'buffer_minutes' => '30',
        'lead_hours' => '48',
        'window_days' => '90',
        'area_text' => 'Serving Northeast Florida. South Georgia, Palm Coast and locations farther out include a travel fee.',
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
        ['media-services-agreement', 'Media services agreement', "Sets out the scope of work so we're both clear on what's included. It protects you and us in the unlikely event of a dispute.", 'assets/docs/Media-Services-Agreement.pdf'],
        ['residential-pre-shoot-checklist', 'Residential pre shoot checklist', 'A handy checklist to help homeowners get their home ready for a real estate shoot.', 'assets/docs/Residential-Pre-Shoot-Checklist.pdf'],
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
              SELECT 'media-services-agreement-before-2027', 'Media services agreement, earlier version', 'Replaced by version 20 in December 2026.', file_name, mime, size_bytes, data, version, 90, 1, 'internal', ? FROM documents WHERE id = ?", [$now, (int) $old['id']]);
        $run('UPDATE documents SET file_name = NULL, mime = NULL, size_bytes = 0, data = NULL, version = version + 1 WHERE id = ?', [(int) $old['id']]);
    }
    if ($run("SELECT id FROM documents WHERE slug = 'creative-process'")->fetchColumn() === false) {
        $run('INSERT INTO documents (slug, title, description, file_url, sort, active, updated_at) VALUES (?, ?, ?, ?, 1, 1, ?)', ['creative-process', 'Our creative process',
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
            ['Stand Out', 300000, 10000, 0, ['5 to 10 pages: home, about, services, contact and more', 'Custom responsive design, mobile friendly', 'Contact form and basic SEO setup',
                'Simple CMS for editing text and images', 'Timeline: 3 to 6 weeks']],
            ['Blow Them Away', 800000, 25000, 1, ['11 to 20 pages with custom layouts', 'Blog or resource section, full CMS', 'Integrations: CRM, email marketing, payments, booking',
                'Animations, advanced SEO and analytics setup', 'Performance and accessibility optimization', 'Timeline: 2 to 4 months']],
            ['Out of This World', 1500000, 50000, 0, ['Custom web app features: user accounts, dashboards, portals', 'Ecommerce with custom checkout or inventory logic', 'Complex API integrations and a custom backend',
                'Advanced animations, 3D and interactive elements', 'Multi language, security hardening and load testing', 'Ongoing support and maintenance plan', 'Timeline: 4 to 6 months or more']],
        ] as $i => [$title, $price, $monthly, $dark, $bullets]) {
            $run('INSERT INTO packages (category_id, title, full_name, price_cents, bullets, dark, sort, active, starting_at, monthly_cents) VALUES (?, ?, ?, ?, ?, ?, ?, 1, 1, ?)',
                [$cid, $title, $title . ' website', $price, implode("\n", $bullets), $dark, $i + 1, $monthly]);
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
                'bullets' => implode("\n", $p['bullets']), 'duration_minutes' => $p['duration'], 'dark' => $p['dark'], 'sort' => $p['sort'],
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
