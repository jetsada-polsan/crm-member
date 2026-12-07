<?php

namespace Tests\Unit;

use App\Modules\CRM\ProductCoverCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ProductCoverCatalogTest extends TestCase
{
    private function publicRoot(): string
    {
        return dirname(__DIR__, 3).DIRECTORY_SEPARATOR.'web'.DIRECTORY_SEPARATOR.'crm'.DIRECTORY_SEPARATOR.'public';
    }

    public function test_every_catalog_cover_exists_as_compact_square_webp(): void
    {
        $catalog = ProductCoverCatalog::catalog();

        $this->assertGreaterThanOrEqual(30, count($catalog));

        $publicRoot = $this->publicRoot();
        foreach ($catalog as $slug => $entry) {
            $this->assertSame('/catalog-covers/'.$slug.'.webp', $entry['url']);
            $this->assertNotSame('', trim($entry['label']));

            $filePath = $publicRoot.str_replace('/', DIRECTORY_SEPARATOR, $entry['url']);
            $this->assertFileExists($filePath, "Missing WebP cover for slug [{$slug}] at {$filePath}");

            $bytes = filesize($filePath);
            $this->assertIsInt($bytes);
            $this->assertGreaterThan(500, $bytes);
            $this->assertLessThanOrEqual(25600, $bytes, "Cover [{$slug}] exceeds 25 KB ({$bytes} B)");

            $imageInfo = @getimagesize($filePath);
            $this->assertIsArray($imageInfo, "Invalid WebP image metadata for [{$slug}]");
            $this->assertSame(360, $imageInfo[0], "Width mismatch for [{$slug}]");
            $this->assertSame(360, $imageInfo[1], "Height mismatch for [{$slug}]");
            $this->assertSame('image/webp', $imageInfo['mime']);
        }
    }

    /**
     * All 26 active price-book='0' ERP categories plus 4 inactive/admin codes.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function categoryDefaultsProvider(): array
    {
        return [
            '101 marinated' => ['101', 'หมูหมัก/ไก่หมัก', '/catalog-covers/marinated-meat.webp'],
            '102 pork cuts' => ['102', 'ชิ้นส่วนหมู', '/catalog-covers/pork-cuts.webp'],
            '103 fresh chicken' => ['103', 'ไก่สด', '/catalog-covers/chicken-fresh.webp'],
            '104 frozen chicken' => ['104', 'ไก่แช่แข็ง', '/catalog-covers/chicken-frozen.webp'],
            '105 fish' => ['105', 'ปลา', '/catalog-covers/fish.webp'],
            '106 squid' => ['106', 'ปลาหมึก', '/catalog-covers/squid.webp'],
            '107 shrimp/shellfish' => ['107', 'กุ้ง/หอย', '/catalog-covers/shrimp-shellfish.webp'],
            '108 beef' => ['108', 'เนื้อวัว', '/catalog-covers/beef.webp'],
            '109 crab' => ['109', 'ปู', '/catalog-covers/crab.webp'],
            '110 duck' => ['110', 'เป็ด', '/catalog-covers/duck.webp'],
            '111 processed pork' => ['111', 'หมูสไลด์/หมูแปรรูป', '/catalog-covers/pork-processed.webp'],
            '201 meatballs/sausages' => ['201', 'ลูกชิ้น/ไส้กรอก', '/catalog-covers/meatballs-sausages.webp'],
            '202 edible insects' => ['202', 'แมลง', '/catalog-covers/edible-insects.webp'],
            '203 noodles' => ['203', 'เส้น', '/catalog-covers/noodles.webp'],
            '204 snacks' => ['204', 'ของกินเล่น', '/catalog-covers/snacks.webp'],
            '205 produce' => ['205', 'ผัก-ผลไม้', '/catalog-covers/produce.webp'],
            '206 seasoning sauces' => ['206', 'เครื่องปรุงรส', '/catalog-covers/seasoning-sauces.webp'],
            '207 dipping sauce' => ['207', 'น้ำจิ้ม', '/catalog-covers/dipping-sauce.webp'],
            '208 packaging' => ['208', 'Packing/บรรจุภัณฑ์', '/catalog-covers/food-boxes.webp'],
            '300 household' => ['300', 'อุปโภค', '/catalog-covers/household.webp'],
            '301 beverages' => ['301', 'เครื่องดื่ม', '/catalog-covers/beverages.webp'],
            '302 bakery' => ['302', 'เบเกอรี่', '/catalog-covers/bakery.webp'],
            '501 ice cream' => ['501', 'ไอศครีม', '/catalog-covers/ice-cream.webp'],
            '801 candy' => ['801', 'ขนม ลูกอม', '/catalog-covers/candy.webp'],
            '901 eggs' => ['901', 'ไข่ไก่', '/catalog-covers/eggs.webp'],
            '999 spices' => ['999', 'เครื่องเทศ', '/catalog-covers/spices-herbs.webp'],
            'CC cancelled' => ['CC', 'สินค้ายกเลิก', '/catalog-covers/food-pack.webp'],
            'CO expenses' => ['CO', 'ค่าใช้จ่าย', '/catalog-covers/food-pack.webp'],
            'PK office supplies' => ['PK', 'ของใช้ในออฟิศ', '/catalog-covers/food-boxes.webp'],
            'AS assets' => ['AS', 'ทรัพย์สิน', '/catalog-covers/household.webp'],
        ];
    }

    #[DataProvider('categoryDefaultsProvider')]
    public function test_all_thirty_erp_category_codes_resolve_to_existing_webp(
        string $categoryCode,
        string $categoryName,
        string $expectedUrl
    ): void {
        $resolved = ProductCoverCatalog::resolveUrl($categoryCode, $categoryName, '');

        $this->assertSame($expectedUrl, $resolved['url']);
        $this->assertNotSame('', trim($resolved['label']));
        $this->assertFileExists($this->publicRoot().str_replace('/', DIRECTORY_SEPARATOR, $resolved['url']));
    }

    public function test_null_and_category_name_only_inputs_return_guaranteed_covers(): void
    {
        $floor = ProductCoverCatalog::resolveUrl(null, null, null);
        $this->assertSame('/catalog-covers/food-pack.webp', $floor['url']);
        $this->assertNotSame('', $floor['label']);

        $empty = ProductCoverCatalog::resolveUrl('', '', '');
        $this->assertSame('/catalog-covers/food-pack.webp', $empty['url']);

        $byNameOnly = ProductCoverCatalog::resolveUrl(null, 'เครื่องดื่ม', null);
        $this->assertSame('/catalog-covers/beverages.webp', $byNameOnly['url']);
    }

    /**
     * Real-world Thai product disambiguation cases and cross-category brand traps.
     *
     * @return array<string, array{?string, ?string, ?string, string}>
     */
    public static function thaiKeywordDisambiguationProvider(): array
    {
        return [
            'packaging brand carp cup' => ['208', 'Packing/บรรจุภัณฑ์', 'ปลาคาร์ฟ แก้วถัง 30oz เรียบ 116', '/catalog-covers/plastic-cups.webp'],
            'packaging brand carp straws' => ['208', 'Packing/บรรจุภัณฑ์', 'ปลาคาร์ฟ หลอดไข่มุก 11mm. สีน้ำตาล', '/catalog-covers/straws.webp'],
            'packaging brand blue crab bag' => ['208', 'Packing/บรรจุภัณฑ์', 'ถุงร้อนใส 7x11 ปูน้ำเงิน', '/catalog-covers/plastic-bags.webp'],
            'packaging brand red rooster chopsticks' => ['208', 'Packing/บรรจุภัณฑ์', 'ตะเกียบ 50คู่จีน ตราไก่แดง', '/catalog-covers/cutlery-skewers.webp'],
            'packaging clear bowls pp-45' => ['208', 'Packing/บรรจุภัณฑ์', '#SB ชามใส PP-45 (50ใบ*18แถว/ลัง)', '/catalog-covers/clear-bowls.webp'],
            'packaging foam duck box' => ['208', 'Packing/บรรจุภัณฑ์', 'โฟม SB502 (โฟมเป็ด 5 แถว/ลัง)', '/catalog-covers/food-boxes.webp'],
            'cup carrier bag inside condiments' => ['206', 'เครื่องปรุงรส', 'ถุงหิ้วแก้ว ตรางาช้าง 4*14', '/catalog-covers/plastic-cups.webp'],
            'squid brand fish sauce' => ['206', 'เครื่องปรุงรส', 'ปลาหมึก น้ำปลาแท้ 700มล.', '/catalog-covers/seasoning-sauces.webp'],
            'vinegar not orange juice' => ['206', 'เครื่องปรุงรส', 'น้ำส้มสายชูตราม้าบิน (ขนาด700 cc.)', '/catalog-covers/seasoning-sauces.webp'],
            'sweet chili dipping sauce' => ['206', 'เครื่องปรุงรส', 'น้ำจิ้มไก่ แม่ประนอม 390ml.', '/catalog-covers/dipping-sauce.webp'],
            'nissin cup noodles in condiments' => ['206', 'เครื่องปรุงรส', 'นิสชินคัพ รสไก่เผ็ดเกาหลี 71g.', '/catalog-covers/noodles.webp'],
            'palm oil inside beverages' => ['301', 'เครื่องดื่ม', 'เกสร น้ำมันปาล์ม(ขวด) 1 L.', '/catalog-covers/cooking-oil.webp'],
            'mirinda soda not cooking mirin' => ['301', 'เครื่องดื่ม', 'มิรินด้ารสส้ม 345 มล.', '/catalog-covers/beverages.webp'],
            'glass bottle juice not cup' => ['301', 'เครื่องดื่ม', 'ควีน น้ำส้มขวดแก้ว 750มล.', '/catalog-covers/beverages.webp'],
            'canned coffee inside beverages' => ['301', 'เครื่องดื่ม', 'เนสกาแฟ ลาเต้ 180มล.', '/catalog-covers/coffee-tea.webp'],
            'butter inside bakery' => ['302', 'เบเกอรี่', 'อลาวรี่ เนยแท้ชนิดเค็ม 90g.', '/catalog-covers/dairy-cheese.webp'],
            'baking soda inside bakery not soda drink' => ['302', 'เบเกอรี่', 'แม็กกาแรด เบกิ้งโซดา 300g.', '/catalog-covers/flour-dry-condiments.webp'],
            'fresh chicken wingtip not fish' => ['103', 'ไก่สด', 'ปลายปีก/ปลายแหลม ไก่ (ชั่งน้ำหนัก)', '/catalog-covers/chicken-fresh.webp'],
            'frozen sun valley chicken not lays candy' => ['104', 'ไก่แช่แข็ง', 'เนื้อน่องไก่ ตรา ซันแวลเลย์ แพ็ค 1kg.', '/catalog-covers/chicken-frozen.webp'],
            'lotus chicken drumstick biscuit snack' => ['801', 'ขนม ลูกอม', 'น่องไก่ โลตัส รสแซ่บซี๊ด', '/catalog-covers/candy.webp'],
            'marinated black pepper pork' => ['101', 'หมูหมัก/ไก่หมัก', 'หมูหมักพริกไทยดำ (Pop Star) แพ็ค 1 kg.', '/catalog-covers/marinated-meat.webp'],
            'pork clear bag packaging note' => ['102', 'ชิ้นส่วนหมู', 'นมหมู ถุงใส(นน.ชั่งออก)', '/catalog-covers/pork-cuts.webp'],
            'pineapple cut squid not fruit' => ['106', 'ปลาหมึก', 'บั้งสับปะรด AAA 1 kg.', '/catalog-covers/squid.webp'],
            'mussel shell not insect' => ['107', 'กุ้ง/หอย', 'เนื้อหอยแมลงภู่ชิลี แพ็ค 1 kg.', '/catalog-covers/shrimp-shellfish.webp'],
            'fishcake snack not bakery cake' => ['204', 'ของกินเล่น', 'ฟรุ๊ตตี้ฟิชเค้ก TVI แพ็ค 500g.', '/catalog-covers/snacks.webp'],
            'salted egg bun dim sum not eggs' => ['204', 'ของกินเล่น', 'ซาลาเปาใส้ไข่เค็ม TVI แพ็ค 500g.', '/catalog-covers/dim-sum.webp'],
            'glass noodles brand not cup' => ['203', 'เส้น', 'วุ้นเส้นสด ต้นแก้ว 500g.', '/catalog-covers/noodles.webp'],
            'expense motor oil skips cooking oil' => ['CO', 'ค่าใช้จ่าย', 'น้ำมันเครื่อง 10W-40', '/catalog-covers/food-pack.webp'],
            'cancelled fries resolved by product name' => ['CC', 'สินค้ายกเลิก', 'เฟรนช์ฟรายส์เส้นหยัก 1 กก.', '/catalog-covers/french-fries.webp'],
        ];
    }

    #[DataProvider('thaiKeywordDisambiguationProvider')]
    public function test_thai_keywords_disambiguate_cross_category_traps(
        ?string $categoryCode,
        ?string $categoryName,
        ?string $productName,
        string $expectedUrl
    ): void {
        $resolved = ProductCoverCatalog::resolveUrl($categoryCode, $categoryName, $productName);

        $this->assertSame($expectedUrl, $resolved['url']);
        $this->assertFileExists($this->publicRoot().str_replace('/', DIRECTORY_SEPARATOR, $resolved['url']));
    }
}
