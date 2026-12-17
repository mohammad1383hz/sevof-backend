<?php

namespace Tests\Unit;

use App\Services\Wp\PageProduct\PageProductSeoWpPublishService;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

/** خطای 500 پلاگین: علت واقعی (detail) باید به پیام کاربر برسد، نه فقط «به خطا خورد». */
class PageProductSeoPluginErrorDetailTest extends TestCase
{
    private function errorMessage(array $result): string
    {
        $service = (new ReflectionClass(PageProductSeoWpPublishService::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(PageProductSeoWpPublishService::class, 'errorMessage');
        $method->setAccessible(true);

        return $method->invoke($service, $result);
    }

    public function test_missing_class_detail_names_the_conflicting_plugin(): void
    {
        $message = $this->errorMessage([
            'ok' => false,
            'status_code' => 500,
            'body' => [
                'code' => 'sevof_product_update_exception',
                'detail' => 'Class "RightPress_Product_Price_Shop" not found',
            ],
        ]);

        $this->assertStringContainsString('RightPress_Product_Price_Shop', $message);
        $this->assertStringContainsString('deactivate it temporarily', $message);
    }

    public function test_other_detail_is_appended_as_is(): void
    {
        $message = $this->errorMessage([
            'ok' => false,
            'status_code' => 500,
            'body' => [
                'code' => 'sevof_product_update_exception',
                'detail' => 'Call to a member function get_id() on null',
            ],
        ]);

        $this->assertStringContainsString('Call to a member function get_id() on null', $message);
    }

    public function test_save_warning_is_reported_as_a_published_note(): void
    {
        $service = (new ReflectionClass(PageProductSeoWpPublishService::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(PageProductSeoWpPublishService::class, 'publishNotes');
        $method->setAccessible(true);
        (new \ReflectionProperty(PageProductSeoWpPublishService::class, 'limitNotes'))->setValue($service, []);

        $notes = $method->invoke($service, ['description' => 'x'], [], [
            'ok' => true,
            'body' => [
                'updated_fields' => ['description'],
                'save_warning' => 'Class "RightPress_Product_Price_Shop" not found',
            ],
        ]);

        $this->assertCount(1, $notes);
        $this->assertStringContainsString('The product was saved', $notes[0]);
        $this->assertStringContainsString('RightPress_Product_Price_Shop', $notes[0]);
    }

    public function test_without_detail_the_generic_message_stays(): void
    {
        $message = $this->errorMessage([
            'ok' => false,
            'status_code' => 500,
            'body' => ['code' => 'sevof_product_update_exception'],
        ]);

        $this->assertSame('The plugin failed while saving the product in WooCommerce.', $message);
    }
}
