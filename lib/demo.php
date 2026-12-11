<?php
declare(strict_types=1);

/** Create or refresh the public sample page at /p/demo in the given workspace. */
function lp_seed_demo(int $wsId): int
{
    $d = array_merge(lp_defaults('Glow Skin Clinic'), [
        'demo' => 1,
        'brand_name' => 'Glow Skin Clinic',
        'color' => '#B23A6A',
        'offer_note' => 'Free consultations this week',
        'headline' => 'Clear, healthy skin starts with a free consultation',
        'subheadline' => 'Meet a qualified dermatologist, get a personalised treatment plan and a written quote before you decide anything.',
        'bullets' => "20-minute consultation with a dermatologist\nTreatment plan and price in writing\nWeekday and weekend slots available",
        'cta_text' => 'Book my free consultation',
        'field_city' => 1, 'field_email' => 0, 'field_message' => 1,
        'consent_text' => 'I agree to receive appointment updates from Glow Skin Clinic on WhatsApp.',
        'stats' => "4.8 / 5 | Google rating\n6,000+ | patients treated\n12 years | of practice\nSame day | appointments",
        'benefits_title' => 'Why patients choose Glow',
        'benefits' => "Qualified dermatologists | Every consultation is with an MD dermatologist, not a sales executive.\nPlans that fit your skin | Acne, pigmentation, hair fall or ageing: we treat the cause, not just the symptoms.\nHonest pricing | You get the full cost in writing before treatment starts. No surprise add-ons.\nModern equipment | US-FDA approved lasers and peels, used by trained staff.\nFollow-up on WhatsApp | Questions after your visit? Message your care team any time.\nFlexible timings | Open 10 AM to 8 PM, all seven days.",
        'steps_title' => 'Your first visit, step by step',
        'steps' => "Book online | Fill the form. It takes 20 seconds.\nGet a WhatsApp message | Our team confirms a time that suits you.\nMeet your dermatologist | Skin analysis, treatment plan and a written quote, free.",
        'reviews_title' => 'What patients say',
        'reviews' => "I had acne scars for years. The doctor explained every option and the cost upfront. Three sessions in and I can see the difference. | Sneha R., Kondapur\nBooked on a Sunday, got a WhatsApp reply in ten minutes and an appointment the same evening. Very professional. | Arjun M., Gachibowli\nNo pressure to buy packages, which I really liked. Clear advice and a clean, modern clinic. | Fatima K., Madhapur",
        'faq_title' => 'Questions, answered',
        'faqs' => "Is the consultation really free? | Yes. The first 20-minute consultation and skin analysis are free, with no obligation to take treatment.\nWho will I meet? | A qualified MD dermatologist. Treatments are carried out by trained clinical staff under the doctor's supervision.\nHow soon can I get an appointment? | Usually the same day or the next day. We confirm your slot on WhatsApp.\nDo you treat hair fall too? | Yes, we treat hair fall and scalp conditions as well as skin concerns.\nWill my details be shared? | No. Your details are used only to contact you about your appointment.",
        'final_title' => 'Book your free skin consultation today',
        'final_text' => 'Pick a time that suits you. Our team will confirm on WhatsApp within minutes.',
        'thanks_title' => 'Thank you! Your request is in.',
        'thanks_text' => 'Our care team will message you on WhatsApp shortly to confirm your consultation time.',
        'wa_text' => 'Hi Glow Skin Clinic, I would like to book a free consultation.',
        'address' => 'Gachibowli, Hyderabad (sample address)',
        'seo_title' => 'Free skin consultation | Glow Skin Clinic (LeadWave sample page)',
    ]);
    $json = json_encode($d, JSON_UNESCAPED_UNICODE);
    $id = (int)val("SELECT id FROM landing_pages WHERE slug = 'demo'");
    if ($id) {
        q("UPDATE landing_pages SET template = 'full', data = ?, status = 'published', updated_at = NOW() WHERE id = ?", [$json, $id]);
        return $id;
    }
    $acct = wa_account($wsId);
    q("INSERT INTO landing_pages (workspace_id, wa_account_id, slug, title, template, data, status, updated_at) VALUES (?,?,?,?,?,?,?,NOW())",
        [$wsId, $acct['id'] ?? null, 'demo', 'Sample: free skin consultation', 'full', $json, 'published']);
    return (int)db()->lastInsertId();
}
