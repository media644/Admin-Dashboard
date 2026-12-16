<?php
/* First contents of the database: the services, packages, prices and add ons that were
   on the website when the booking system was built, plus default settings. After the
   first run, everything here is edited in the admin, not in this file. */
defined('CDI') || exit;

function seed(PDO $pdo): void
{
    $data = json_decode(<<<'JSON'
{
 "services": [
  {
   "slug": "residential",
   "name": "Residential real estate",
   "description": "Interiors, exteriors, aerials and twilight shots that help listings stand out.",
   "image": "assets/photos/2026/11/CDI02313_twilight_f06bf0a8",
   "duration": 120,
   "sort": 1
  },
  {
   "slug": "commercial",
   "name": "Commercial real estate",
   "description": "Aerials, exteriors and interiors for offices, retail, restaurants and multiunit sites.",
   "image": "assets/photos/2026/11/Drone-2",
   "duration": 120,
   "sort": 2
  },
  {
   "slug": "construction",
   "name": "Construction progress",
   "description": "Repeat aerials from the same vantage points, so you can watch the build move forward.",
   "image": "assets/photos/2026/06/Birchmeier-Recent-1",
   "duration": 120,
   "sort": 3
  },
  {
   "slug": "events",
   "name": "Events",
   "description": "Festivals, races, galas and community days, covered from the ground and the air.",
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
   "intro": "Complete listing packages, priced by the size of the property.",
   "sizes": [
    "Up to 2,000 SQ FT",
    "2,001 to 3,500 SQ FT",
    "3,501 to 5,000 SQ FT",
    "Over 5,000 SQ FT"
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
      "Drone Photos",
      "Zillow Virtual Tour & Floor Plan",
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
      85000,
      110000
     ],
     "bullets": [
      "Unlimited HDR Photos",
      "Drone Photos",
      "Zillow Virtual Tour & Floor Plan",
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
     "name": "4K Listing Video",
     "note": null,
     "price": 20000,
     "tiers": [
      20000,
      27500,
      40000,
      60000
     ],
     "sort": 4
    }
   ],
   "note_title": null,
   "note_text": null
  },
  {
   "slug": "sports",
   "service": "sports",
   "title": "Sports Media Coverage",
   "intro": "Highlight reels and media packages for athletes and teams.",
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
      "1 day shoot",
      "Up to 90 second final video"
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
      "1 day shoot",
      "Up to 2 minute final video",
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
      "1 day shoot",
      "Up to 2 minute final video"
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
      "1 day shoot",
      "Up to 2 minute final video",
      "Up to 40 edited photos"
     ],
     "duration": null,
     "dark": 1,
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
   "intro": "Edited headshots for individuals and groups.",
   "sizes": [],
   "cols": 3,
   "sort": 3,
   "packages": [
    {
     "title": "Individual Session",
     "full_name": "Individual Session",
     "price": 25000,
     "tiers": null,
     "bullets": [
      "Up to 3 edited photos"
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
     "sort": 3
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
   "intro": "Photography packages, priced by the size of the space. Video options available.",
   "sizes": [],
   "cols": 3,
   "sort": 4,
   "packages": [
    {
     "title": "Small Space",
     "full_name": "Small Space, up to 3,000 SQ FT",
     "price": 50000,
     "tiers": null,
     "bullets": [
      "Photo only",
      "Up to 3,000 SQ FT"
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
      "Photo only",
      "3,001 to 5,000 SQ FT"
     ],
     "duration": null,
     "dark": 0,
     "sort": 2
    },
    {
     "title": "Large Space",
     "full_name": "Large Space, 5,001 to 10,000 SQ FT",
     "price": 150000,
     "tiers": null,
     "bullets": [
      "Photo only",
      "5,001 to 10,000 SQ FT"
     ],
     "duration": null,
     "dark": 1,
     "sort": 3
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
   "intro": "Edited photos and videos from a single visit. Includes drone if airspace allows.",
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
      "Up to 40 edited photos",
      "6 edited videos, up to 1 minute each"
     ],
     "duration": 480,
     "dark": 1,
     "sort": 2
    }
   ],
   "addons": [],
   "note_title": null,
   "note_text": null
  },
  {
   "slug": "construction",
   "service": "construction",
   "title": "Construction Site Progress Media",
   "intro": "A visual record of your project across 12 site visits.",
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
      "Aerial and land photos",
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
      "Aerial and land photos",
      "Aerial video",
      "12 site visits"
     ],
     "duration": null,
     "dark": 1,
     "sort": 2
    }
   ],
   "addons": [],
   "note_title": null,
   "note_text": null
  },
  {
   "slug": "event-photography",
   "service": "events",
   "title": "Event Photography",
   "intro": "Photo only. Includes drone if airspace allows.",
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
   "addons": [],
   "note_title": null,
   "note_text": null
  },
  {
   "slug": "event-videography",
   "service": "events",
   "title": "Event Videography",
   "intro": "Video only. Includes drone if airspace allows.\nAll packages include up to a 3 minute final edited video.",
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
   "addons": [],
   "note_title": null,
   "note_text": null
  },
  {
   "slug": "event-photo-video",
   "service": "events",
   "title": "Event Photo & Video Coverage",
   "intro": "Photo and video together. Includes drone if airspace allows.",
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
      "Photo and video coverage",
      "Drone if airspace allows"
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
      "Photo and video coverage",
      "Drone if airspace allows"
     ],
     "duration": 480,
     "dark": 1,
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
   "intro": "Appetizing photos for menus, delivery apps, websites and social posts, shot on location at your restaurant.",
   "sizes": [],
   "cols": 2,
   "sort": 10,
   "packages": [
    {
     "title": "Food Photography",
     "full_name": "Food Photography",
     "price": null,
     "tiers": null,
     "bullets": [
      "Plated and overhead dish photography",
      "Full menu shoots",
      "Images sized for menus, delivery apps and social media"
     ],
     "duration": null,
     "dark": 0,
     "sort": 1
    }
   ],
   "addons": [],
   "note_title": null,
   "note_text": null
  }
 ]
}
JSON, true);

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
        'lead_hours' => '24',
        'window_days' => '90',
        'area_text' => 'Serving Northeast Florida. South Georgia, Palm Coast and locations farther out include a travel fee.',
        'allow_card' => '1',
        'allow_invoice' => '1',
        'invoice_days' => '7',
        'agreement_url' => 'assets/docs/Media-Services-Agreement.pdf',
    ];
    $st = $pdo->prepare('INSERT INTO settings (k, v) VALUES (?, ?)');
    foreach ($defaults as $k => $v) $st->execute([$k, $v]);
}
