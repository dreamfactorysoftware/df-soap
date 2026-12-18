<?php

namespace DreamFactory\Core\Soap\Tests\Services;

use DreamFactory\Core\Exceptions\ServiceUnavailableException;
use DreamFactory\Core\Soap\Models\SoapConfig;
use DreamFactory\Core\Soap\Services\Soap;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;

/**
 * SOAP service options and WSDL locations while DF_SCRIPTING_DISABLE turns off all scripting.
 */
class SoapScriptingSettingTest extends TestCase
{
    /** @var Container|null */
    protected $previous;

    /** @var string */
    protected $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir() . '/df-soap-setting-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/storage/wsdl', 0777, true);
        mkdir($this->dir . '/outside');
        copy(__DIR__ . '/../fixtures/ping.wsdl', $this->dir . '/storage/wsdl/ping.wsdl');
        copy(__DIR__ . '/../fixtures/ping.wsdl', $this->dir . '/outside/ping.wsdl');

        $this->previous = Container::getInstance();
        $app = new Application($this->dir);
        Container::setInstance($app);
        $app->instance('config', new Repository(['df' => ['scripting' => ['disable' => null]]]));
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previous);
        foreach (['storage/wsdl/ping.wsdl', 'outside/ping.wsdl'] as $file) {
            @unlink($this->dir . '/' . $file);
        }
        foreach (['storage/wsdl', 'storage', 'outside', ''] as $folder) {
            @rmdir($this->dir . '/' . $folder);
        }

        parent::tearDown();
    }

    protected function model($wsdl, $options = null)
    {
        $model = new SoapConfig();
        $model->setAttribute('wsdl', $wsdl);
        $model->setAttribute('options', $options);

        return $model;
    }

    protected function assertRefused($wsdl, $options, string $message)
    {
        $model = $this->model($wsdl, $options);
        try {
            $model->validate($model->getAttributes());
            $this->fail('refused on save: ' . json_encode([$wsdl, $options]));
        } catch (ServiceUnavailableException $ex) {
            $this->assertSame($message, $ex->getMessage());
            $this->assertSame(503, $ex->getStatusCode());
        }
        try {
            Soap::checkConfigAvailable($wsdl, $options);
            $this->fail('refused on connect: ' . json_encode([$wsdl, $options]));
        } catch (ServiceUnavailableException $ex) {
            $this->assertSame($message, $ex->getMessage());
        }
    }

    public function testConfigurationUnchangedWhenSettingIsNotAll()
    {
        foreach ([null, 'php', 'no'] as $setting) {
            config(['df.scripting.disable' => $setting]);
            $model = $this->model('file://' . $this->dir . '/outside/ping.wsdl', ['typemap' => [], 'classmap' => []]);
            $this->assertTrue($model->validate($model->getAttributes()));
        }
    }

    public function testHandlerOptionsAndWsdlOutsideStorageAreRefusedWhenAllScriptingIsDisabled()
    {
        config(['df.scripting.disable' => 'all']);

        $allowed = [
            [null, ['location' => 'https://soap.example.com/ping', 'uri' => 'urn:ping']],
            ['https://soap.example.com/ping?wsdl', ['soap_version' => 'SOAP_1_2', 'trace' => true]],
            ['ping.wsdl', null],
            ['{wsdl_lookup}', null],
            [$this->dir . '/storage/wsdl/ping.wsdl', ['stream_context' => '{"http":{"timeout":5}}']],
        ];
        foreach ($allowed as [$wsdl, $options]) {
            $model = $this->model($wsdl, $options);
            $this->assertTrue($model->validate($model->getAttributes()), json_encode($wsdl));
            Soap::checkConfigAvailable($wsdl, $options);
        }

        foreach (['typemap', 'classmap', 'TypeMap'] as $option) {
            $name = strtolower($option);
            $this->assertRefused('https://soap.example.com/ping?wsdl', [$option => [], 'trace' => true],
                "The SOAP option $name is not available while all scripting is disabled for this instance. " .
                'Remove it from the service options.');
        }

        $message = 'A WSDL other than an http or https URL or a file in the WSDL storage folder is not available ' .
            'while all scripting is disabled for this instance. Use an http or https URL, or the name of a file in ' .
            $this->dir . '/storage/wsdl.';
        foreach (['file://' . $this->dir . '/storage/wsdl/ping.wsdl', $this->dir . '/outside/ping.wsdl',
                     $this->dir . '/storage/wsdl/../../outside/ping.wsdl', $this->dir . '/storage/wsdl/missing.wsdl',
                     'php://filter/resource=' . $this->dir . '/storage/wsdl/ping.wsdl', 'ftp://soap.example.com/ping.wsdl',
                     'folder/ping.wsdl'] as $wsdl) {
            $this->assertRefused($wsdl, null, $message);
        }
    }
}
