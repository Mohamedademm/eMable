<?php

declare(strict_types=1);

namespace App\Property\Infrastructure\ReferenceData;

/**
 * Donnees initiales des referentiels (L2-e) : pays, 24 gouvernorats de Tunisie (codes ISO 3166-2:TN),
 * quelques villes et quartiers de DEMONSTRATION (l'import complet des delegations arrive au Lot 3),
 * types de biens, equipements. Noms FR / AR / EN.
 *
 * Chargees par ReferenceDataLoader (idempotent : une cle = un code stable).
 */
final class ReferenceData
{
    public const COUNTRY = ['code' => 'TN', 'fr' => 'Tunisie', 'ar' => 'تونس', 'en' => 'Tunisia'];

    /**
     * @var list<array{code: string, fr: string, ar: string, en: string}> les 24 gouvernorats
     */
    public const REGIONS = [
        ['code' => 'TN-11', 'fr' => 'Tunis', 'ar' => 'تونس', 'en' => 'Tunis'],
        ['code' => 'TN-12', 'fr' => 'Ariana', 'ar' => 'أريانة', 'en' => 'Ariana'],
        ['code' => 'TN-13', 'fr' => 'Ben Arous', 'ar' => 'بن عروس', 'en' => 'Ben Arous'],
        ['code' => 'TN-14', 'fr' => 'La Manouba', 'ar' => 'منوبة', 'en' => 'Manouba'],
        ['code' => 'TN-21', 'fr' => 'Nabeul', 'ar' => 'نابل', 'en' => 'Nabeul'],
        ['code' => 'TN-22', 'fr' => 'Zaghouan', 'ar' => 'زغوان', 'en' => 'Zaghouan'],
        ['code' => 'TN-23', 'fr' => 'Bizerte', 'ar' => 'بنزرت', 'en' => 'Bizerte'],
        ['code' => 'TN-31', 'fr' => 'Béja', 'ar' => 'باجة', 'en' => 'Beja'],
        ['code' => 'TN-32', 'fr' => 'Jendouba', 'ar' => 'جندوبة', 'en' => 'Jendouba'],
        ['code' => 'TN-33', 'fr' => 'Le Kef', 'ar' => 'الكاف', 'en' => 'El Kef'],
        ['code' => 'TN-34', 'fr' => 'Siliana', 'ar' => 'سليانة', 'en' => 'Siliana'],
        ['code' => 'TN-41', 'fr' => 'Kairouan', 'ar' => 'القيروان', 'en' => 'Kairouan'],
        ['code' => 'TN-42', 'fr' => 'Kasserine', 'ar' => 'القصرين', 'en' => 'Kasserine'],
        ['code' => 'TN-43', 'fr' => 'Sidi Bouzid', 'ar' => 'سيدي بوزيد', 'en' => 'Sidi Bouzid'],
        ['code' => 'TN-51', 'fr' => 'Sousse', 'ar' => 'سوسة', 'en' => 'Sousse'],
        ['code' => 'TN-52', 'fr' => 'Monastir', 'ar' => 'المنستير', 'en' => 'Monastir'],
        ['code' => 'TN-53', 'fr' => 'Mahdia', 'ar' => 'المهدية', 'en' => 'Mahdia'],
        ['code' => 'TN-61', 'fr' => 'Sfax', 'ar' => 'صفاقس', 'en' => 'Sfax'],
        ['code' => 'TN-71', 'fr' => 'Gafsa', 'ar' => 'قفصة', 'en' => 'Gafsa'],
        ['code' => 'TN-72', 'fr' => 'Tozeur', 'ar' => 'توزر', 'en' => 'Tozeur'],
        ['code' => 'TN-73', 'fr' => 'Kébili', 'ar' => 'قبلي', 'en' => 'Kebili'],
        ['code' => 'TN-81', 'fr' => 'Gabès', 'ar' => 'قابس', 'en' => 'Gabes'],
        ['code' => 'TN-82', 'fr' => 'Médenine', 'ar' => 'مدنين', 'en' => 'Medenine'],
        ['code' => 'TN-83', 'fr' => 'Tataouine', 'ar' => 'تطاوين', 'en' => 'Tataouine'],
    ];

    /**
     * Villes de demonstration.
     *
     * @var list<array{code: string, region: string, fr: string, ar: string, en: string}>
     */
    public const CITIES = [
        ['code' => 'tunis-ville', 'region' => 'TN-11', 'fr' => 'Tunis', 'ar' => 'تونس', 'en' => 'Tunis'],
        ['code' => 'la-marsa', 'region' => 'TN-11', 'fr' => 'La Marsa', 'ar' => 'المرسى', 'en' => 'La Marsa'],
        ['code' => 'carthage', 'region' => 'TN-11', 'fr' => 'Carthage', 'ar' => 'قرطاج', 'en' => 'Carthage'],
        ['code' => 'le-bardo', 'region' => 'TN-11', 'fr' => 'Le Bardo', 'ar' => 'باردو', 'en' => 'Le Bardo'],
        ['code' => 'ariana-ville', 'region' => 'TN-12', 'fr' => 'Ariana', 'ar' => 'أريانة', 'en' => 'Ariana'],
        ['code' => 'la-soukra', 'region' => 'TN-12', 'fr' => 'La Soukra', 'ar' => 'سكرة', 'en' => 'La Soukra'],
        ['code' => 'raoued', 'region' => 'TN-12', 'fr' => 'Raoued', 'ar' => 'رواد', 'en' => 'Raoued'],
        ['code' => 'nabeul-ville', 'region' => 'TN-21', 'fr' => 'Nabeul', 'ar' => 'نابل', 'en' => 'Nabeul'],
        ['code' => 'hammamet', 'region' => 'TN-21', 'fr' => 'Hammamet', 'ar' => 'الحمامات', 'en' => 'Hammamet'],
        ['code' => 'bizerte-ville', 'region' => 'TN-23', 'fr' => 'Bizerte', 'ar' => 'بنزرت', 'en' => 'Bizerte'],
        ['code' => 'sousse-ville', 'region' => 'TN-51', 'fr' => 'Sousse', 'ar' => 'سوسة', 'en' => 'Sousse'],
        ['code' => 'hammam-sousse', 'region' => 'TN-51', 'fr' => 'Hammam Sousse', 'ar' => 'حمام سوسة', 'en' => 'Hammam Sousse'],
        ['code' => 'monastir-ville', 'region' => 'TN-52', 'fr' => 'Monastir', 'ar' => 'المنستير', 'en' => 'Monastir'],
        ['code' => 'sfax-ville', 'region' => 'TN-61', 'fr' => 'Sfax', 'ar' => 'صفاقس', 'en' => 'Sfax'],
    ];

    /**
     * Quartiers de demonstration.
     *
     * @var list<array{code: string, city: string, fr: string, ar: string, en: string}>
     */
    public const DISTRICTS = [
        ['code' => 'tunis-lac-1', 'city' => 'tunis-ville', 'fr' => 'Lac 1', 'ar' => 'البحيرة 1', 'en' => 'Lac 1'],
        ['code' => 'tunis-lac-2', 'city' => 'tunis-ville', 'fr' => 'Lac 2', 'ar' => 'البحيرة 2', 'en' => 'Lac 2'],
        ['code' => 'tunis-el-menzah', 'city' => 'tunis-ville', 'fr' => 'El Menzah', 'ar' => 'المنزه', 'en' => 'El Menzah'],
        ['code' => 'tunis-montplaisir', 'city' => 'tunis-ville', 'fr' => 'Montplaisir', 'ar' => 'مونبليزير', 'en' => 'Montplaisir'],
        ['code' => 'tunis-lafayette', 'city' => 'tunis-ville', 'fr' => 'Lafayette', 'ar' => 'لافاييت', 'en' => 'Lafayette'],
        ['code' => 'ariana-ennasr', 'city' => 'ariana-ville', 'fr' => 'Ennasr', 'ar' => 'النصر', 'en' => 'Ennasr'],
        ['code' => 'sousse-khezama', 'city' => 'sousse-ville', 'fr' => 'Khezama', 'ar' => 'خزامة', 'en' => 'Khezama'],
    ];

    /**
     * @var list<array{code: string, fr: string, ar: string, en: string, category: string, sort: int}>
     */
    public const PROPERTY_TYPES = [
        ['code' => 'apartment', 'fr' => 'Appartement', 'ar' => 'شقة', 'en' => 'Apartment', 'category' => 'residential', 'sort' => 10],
        ['code' => 'studio', 'fr' => 'Studio', 'ar' => 'ستوديو', 'en' => 'Studio', 'category' => 'residential', 'sort' => 20],
        ['code' => 'duplex', 'fr' => 'Duplex', 'ar' => 'دوبلكس', 'en' => 'Duplex', 'category' => 'residential', 'sort' => 30],
        ['code' => 'villa', 'fr' => 'Villa', 'ar' => 'فيلا', 'en' => 'Villa', 'category' => 'residential', 'sort' => 40],
        ['code' => 'house', 'fr' => 'Maison', 'ar' => 'منزل', 'en' => 'House', 'category' => 'residential', 'sort' => 50],
        ['code' => 'land', 'fr' => 'Terrain', 'ar' => 'أرض', 'en' => 'Land', 'category' => 'land', 'sort' => 60],
        ['code' => 'farm', 'fr' => 'Ferme', 'ar' => 'مزرعة', 'en' => 'Farm', 'category' => 'land', 'sort' => 70],
        ['code' => 'shop', 'fr' => 'Local commercial', 'ar' => 'محل تجاري', 'en' => 'Shop', 'category' => 'commercial', 'sort' => 80],
        ['code' => 'warehouse', 'fr' => 'Entrepôt', 'ar' => 'مخزن', 'en' => 'Warehouse', 'category' => 'commercial', 'sort' => 90],
        ['code' => 'building', 'fr' => 'Immeuble', 'ar' => 'عمارة', 'en' => 'Building', 'category' => 'commercial', 'sort' => 100],
        ['code' => 'office', 'fr' => 'Bureau', 'ar' => 'مكتب', 'en' => 'Office', 'category' => 'professional', 'sort' => 110],
    ];

    /**
     * @var list<array{code: string, fr: string, ar: string, en: string, sort: int}>
     */
    public const AMENITIES = [
        ['code' => 'parking', 'fr' => 'Parking', 'ar' => 'موقف سيارات', 'en' => 'Parking', 'sort' => 10],
        ['code' => 'elevator', 'fr' => 'Ascenseur', 'ar' => 'مصعد', 'en' => 'Elevator', 'sort' => 20],
        ['code' => 'garden', 'fr' => 'Jardin', 'ar' => 'حديقة', 'en' => 'Garden', 'sort' => 30],
        ['code' => 'pool', 'fr' => 'Piscine', 'ar' => 'مسبح', 'en' => 'Swimming pool', 'sort' => 40],
        ['code' => 'terrace', 'fr' => 'Terrasse', 'ar' => 'تراس', 'en' => 'Terrace', 'sort' => 50],
        ['code' => 'balcony', 'fr' => 'Balcon', 'ar' => 'شرفة', 'en' => 'Balcony', 'sort' => 60],
        ['code' => 'sea_view', 'fr' => 'Vue sur mer', 'ar' => 'إطلالة على البحر', 'en' => 'Sea view', 'sort' => 70],
        ['code' => 'air_conditioning', 'fr' => 'Climatisation', 'ar' => 'تكييف', 'en' => 'Air conditioning', 'sort' => 80],
        ['code' => 'central_heating', 'fr' => 'Chauffage central', 'ar' => 'تدفئة مركزية', 'en' => 'Central heating', 'sort' => 90],
        ['code' => 'furnished', 'fr' => 'Meublé', 'ar' => 'مفروش', 'en' => 'Furnished', 'sort' => 100],
        ['code' => 'equipped_kitchen', 'fr' => 'Cuisine équipée', 'ar' => 'مطبخ مجهز', 'en' => 'Equipped kitchen', 'sort' => 110],
        ['code' => 'security', 'fr' => 'Gardiennage', 'ar' => 'حراسة', 'en' => 'Security', 'sort' => 120],
        ['code' => 'cellar', 'fr' => 'Cave', 'ar' => 'قبو', 'en' => 'Cellar', 'sort' => 130],
        ['code' => 'fiber_internet', 'fr' => 'Fibre optique', 'ar' => 'ألياف بصرية', 'en' => 'Fiber internet', 'sort' => 140],
    ];
}
