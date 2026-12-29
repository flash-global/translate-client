<?php

namespace Tests\Fei\Service\Translate\Client;

use Codeception\Stub;
use Codeception\Stub\Expected;
use FastRoute\Dispatcher;
use Fei\ApiClient\RequestDescriptor;
use Fei\ApiClient\ResponseDescriptor;
use Fei\ApiClient\Transport\SyncTransportInterface;
use Fei\Entity\Exception;
use Fei\Service\Logger\Client\Logger;
use Fei\Service\Logger\Entity\Notification;
use Fei\Service\Translate\Client\Exception\TranslateException;
use Fei\Service\Translate\Client\Exception\ValidationException;
use Fei\Service\Translate\Client\Translate;
use Fei\Service\Translate\Client\Utils\ArrayCollection;
use Fei\Service\Translate\Client\Utils\Pattern;
use Fei\Service\Translate\Entity\I18nString;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use ZipArchive;

/**
 * Class TranslateTest
 *
 * @package Tests\Fei\Service\Translate\Client
 */
class TranslateTest extends TestCase
{
    use \LegacyAttributeAssertions;

    public function testConstructorWhenConfigFileNotFound()
    {
        $this->expectException(TranslateException::class);

        Stub::construct(Translate::class, [], [
            'getConfigFilePath' => 'fake-path'
        ]);
    }

    public function testBuildDesfaultSubscriptionWhenNoServerInTheConfig()
    {
        $translate = Stub::make(Translate::class, [
            'getConfig' => Expected::once(function () {
                return [];
            }),
            'getBaseUrl' => Expected::once(function () {
                return 'base-url';
            }),
            'subscribe' => Expected::once(function () {
                return true;
            })
        ]);

        $results = $this->invokeNonPublicMethod($translate, 'buildDefaultSubscription');

        $this->assertEquals(true, $results);
    }

    public function testBuildDesfaultSubscriptionWhenServerIsInTheConfig()
    {
        $translate = Stub::make(Translate::class, [
            'getConfig' => Expected::once(function () {
                return [
                    'servers' => [
                        'fake-url' => [],
                        'fake-url-2' => []
                    ]
                ];
            }),
            'getBaseUrl' => Expected::once(function () {
                return 'base-url';
            }),
            'subscribe' => Expected::exactly(2, function () {
                return true;
            })
        ]);

        $results = $this->invokeNonPublicMethod($translate, 'buildDefaultSubscription');

        $this->assertEquals(true, $results);
    }

    public function testFetchOneNoTransportSet()
    {
        $translate = new Translate([Translate::OPTION_BASEURL => 'http://url']);

        $this->expectException(TranslateException::class);
        //$this->setExpectedExceptionMessage('Transport has to be set');

        $translate->fetchOne(1);
    }

    public function testSubscribeWhenServerIsNull()
    {
        $translate = Stub::construct(Translate::class, [], [
            'getConfig' => [
              'lock_file' => 'lock-fake'
            ],
            'importConfig' => Expected::once(),
            'checkWritableDirectories' => Expected::once(),
            'buildDefaultSubscription' => Expected::once(function () {
                return true;
            })
        ]);

        $result = $translate->subscribe();

        $this->assertTrue($result);
    }

    public function testSubscribeWhenLockFileIsPresent()
    {
        $translate = Stub::construct(Translate::class, [], [
            'getConfig' => [
              'subscribe_lock' => dirname(__DIR__) . '/data/lock_file'
            ],
            'importConfig' => Expected::once(),
            'checkWritableDirectories' => Expected::atLeastOnce(),
        ]);

        $result = $translate->subscribe();

        $this->assertTrue($result);
    }

    public function testCreateLockFile()
    {
        $translate = new Translate();

        $file = dirname(__DIR__) . '/data/tmp_lock';
        $this->invokeNonPublicMethod($translate, 'createLockFile', [$file]);

        $this->assertFileExists($file);
        $this->assertEquals(file_get_contents($file), time());
        unlink($file);
    }

    public function testSubscribeWhenServerIsSetButNoUrlSetInTheConfig()
    {
        $translate = Stub::make(Translate::class, [], [
            'setBaseUrl' => Expected::once(),
            'checkTransport' => Expected::once(),
            'importConfig' => Expected::once(),
            'checkWritableDirectories' => Expected::once(),
            'notify' => Expected::once(),
            'getConfig' => Expected::once(function () {
                return ['lock_file' => 'fake-lock'];
            }),
        ]);
    }

    public function testSubscribeWhenServerAndUrlAreSet()
    {
        $responseMock = $this->getMockBuilder(ResponseDescriptor::class)->onlyMethods(['getBody'])->getMock();
        $responseMock->expects($this->once())->method('getBody')->willReturn('true');

        $translate = Stub::make(Translate::class, [
            'setBaseUrl' => Expected::once(),
            'checkTransport' => Expected::once(),
            'createLockFile' => Expected::once(),
            'checkWritableDirectories' => Expected::once(),
            'getConfig' => Expected::once(function () {
                return [
                    'url' => 'fake-url',
                    'lock_file' => 'fake-lock_file',
                    'subscribe_lock' => 'fake-lock_file'
                ];
            }),
            'send' => Expected::once(function () use ($responseMock) {
                return $responseMock;
            }),
        ]);

        $results = $translate->subscribe('fake-server');

        $this->assertTrue($results);
    }

    public function testUnsubscribeWhenServerIsNotNull()
    {
        $responseMock = $this->getMockBuilder(ResponseDescriptor::class)->onlyMethods(['getBody'])->getMock();
        $responseMock->expects($this->once())->method('getBody')->willReturn('true');

        $file = dirname(__DIR__) . '/data/fake-lock';
        $translate = Stub::make(Translate::class, [
            'getConfig' => Expected::once(function () use ($file) {
                return [
                    'url' => 'fake-url',
                    'lock_file' => $file
                ];
            }),
            'setBaseUrl' => Expected::once(),
            'checkWritableDirectories' => Expected::once(),
            'checkTransport' => Expected::once(),
            'send' => Expected::once(function () use ($responseMock) {
                return $responseMock;
            })
        ]);

        file_put_contents($file, time());

        $results = $translate->unsubscribe('server');

        $this->assertFileDoesNotExist($file);
        $this->assertTrue($results);
    }

    public function testHandleRequestWhenRouteIsFound()
    {
        $cb = function () {
            return 'fake-cb';
        };

        $dispatcherMock = $this->getMockBuilder(Dispatcher::class)->onlyMethods(['dispatch'])->getMock();
        $dispatcherMock->expects($this->once())->method('dispatch')->willReturn([Dispatcher::FOUND, $cb]);

        $translate = Stub::make(Translate::class, [
           'getDispatcher' => $dispatcherMock
        ]);

        $this->assertEquals($translate, $translate->handleRequest('/test?param=value'));
    }

    public function testUnsubscribeWhenServerIsNullAndNoServerIsNSetInTheConfig()
    {
        $responseMock = $this->getMockBuilder(ResponseDescriptor::class)->onlyMethods(['getBody'])->getMock();
        $responseMock->expects($this->once())->method('getBody')->willReturn('true');

        $translate = Stub::make(Translate::class, [
            'checkTransport' => Expected::once(),
            'checkWritableDirectories' => true,
            'getConfig' => Expected::atLeastOnce(function () {
                return [
                    'url' => 'fake-url',
                    'lock_file' => 'fake-lock_file'
                ];
            }),
            'getBaseUrl' => Expected::exactly(2, function () {
                return 'fake-url';
            }),
            'send' => Expected::once(function () use ($responseMock) {
                return $responseMock;
            })
        ]);

        $results = $translate->unsubscribe();

        $this->assertTrue($results);
    }

    public function testUnsubscribeWhenNoUrlIsConfiguredInTheConfig()
    {
        $translate = Stub::make(Translate::class, [
            'checkTransport' => Expected::once(),
            'checkWritableDirectories' => true,
            'getConfig' => Expected::atLeastOnce(function () {
                return [];
            }),
        ]);

        $this->expectException(TranslateException::class);
        //$this->setExpectedExceptionMessage('Call url not configured in the config file!');

        $translate->unsubscribe();
    }

    public function testFetchOne()
    {
        $translate = new Translate([Translate::OPTION_BASEURL => 'http://url']);

        $data = $this->getValidI18nString()->toArray();

        $transport = $this->createMock(SyncTransportInterface::class);
        $transport->expects($this->once())->method('send')->with(
            $this->callback(function (RequestDescriptor $requestDescriptor) use (&$request1) {
                $request1 = $requestDescriptor;

                return true;
            })
        )->willReturn(
            (new ResponseDescriptor())->setBody(json_encode([
                "data" => $data,
                "meta" => [
                    "entity" => "Fei\\Service\\Translate\\Entity\\I18nString"
                ]
            ]))
        );

        $translate->setTransport($transport);

        $result = $translate->fetchOne(1);

        $this->assertEquals($request1->getMethod(), 'GET');
        $this->assertEquals(
            $request1->getUrl(),
            'http://url/api/i18n-string?id=1'
        );
        $this->assertEquals(new I18nString($data), $result);
    }

    public function testFetchLanguages()
    {
        $translate = new Translate([Translate::OPTION_BASEURL => 'http://url']);
        $request = new RequestDescriptor();
        $transport = $this->createMock(SyncTransportInterface::class);
        $transport->expects($this->once())->method('send')->willReturnCallback(
            function (RequestDescriptor $requestDescriptor, $mFlag) use (&$request, &$flag, $transport) {
                $request = $requestDescriptor;
                $flag = $mFlag;
                return (new ResponseDescriptor())->setBody(json_encode(['French' => 'FR_fr']));
            }
        );

        $translate->setTransport($transport);
        $result = $translate->fetchLanguages(true);

        $this->assertEquals($request->getMethod(), 'GET');
        $this->assertEquals($request->getUrl(), 'http://url/api/languages?onlyActive=1');

        $this->assertEquals(['French' => 'FR_fr'], $result);
    }

    public function testStore()
    {
        $translate = new Translate([Translate::OPTION_BASEURL => 'http://url']);

        $request = new RequestDescriptor();
        $flag = null;

        $transport = $this->createMock(SyncTransportInterface::class);
        $transport->expects($this->once())->method('send')->willReturnCallback(
            function (RequestDescriptor $requestDescriptor, $mFlag) use (&$request, &$flag, $transport) {
                $request = $requestDescriptor;
                $flag = $mFlag;
                return (new ResponseDescriptor())->setBody(json_encode(true));
            }
        );

        $translate->setTransport($transport);

        $string = new I18nString();
        $string->setNamespace('/')
            ->setLang('fr')
            ->setKey('KEY')
            ->setContent('Content');
        
        $result = $translate->store($string);

        $this->assertEquals($request->getMethod(), 'POST');
        $this->assertEquals($request->getUrl(), 'http://url/api/i18n-string');
        $this->assertEquals(
            ['entities' => \json_encode([$string->toArray()])],
            $request->getBodyParams()
        );
        $this->assertTrue($result);
    }

    public function testStoreNoTransportSet()
    {
        $translate = new Translate([Translate::OPTION_BASEURL => 'http://url']);

        $this->expectException(TranslateException::class);
        //$this->setExpectedExceptionMessage('Transport has to be set');

        $translate->store(new I18nString());
    }

    public function testUpdateWithoutId()
    {
        $translate = new Translate([Translate::OPTION_BASEURL => 'http://url']);

        $transport = $this->createMock(SyncTransportInterface::class);
        $translate->setTransport($transport);

        $string = new I18nString();
        $string->setNamespace('/')
            ->setLang('fr')
            ->setKey('KEY')
            ->setContent('Content');

        $this->expectException(TranslateException::class);
        $translate->update($string);
    }

    public function testUpdateWhenStringIsNotAnI18nStringInstance()
    {
        $translate = new Translate([Translate::OPTION_BASEURL => 'http://url']);

        $transport = $this->createMock(SyncTransportInterface::class);
        $translate->setTransport($transport);

        $string = 'string';

        $this->expectException(Exception::class);
        //$this->setExpectedExceptionMessage('You have to send an I18nString entity!');
        $translate->update($string);
    }

    public function testUpdate()
    {
        $translate = new Translate([Translate::OPTION_BASEURL => 'http://url']);

        $request = new RequestDescriptor();
        $flag = null;

        $transport = $this->createMock(SyncTransportInterface::class);
        $transport->expects($this->once())->method('send')->willReturnCallback(
            function (RequestDescriptor $requestDescriptor, $mFlag) use (&$request, &$flag, $transport) {
                $request = $requestDescriptor;
                $flag = $mFlag;
                return (new ResponseDescriptor())->setBody(json_encode(true));
            }
        );

        $translate->setTransport($transport);

        $string = new I18nString();
        $string->setNamespace('/')
            ->setId(1)
            ->setLang('fr')
            ->setKey('KEY')
            ->setContent('Content');

        $result = $translate->update($string);

        $this->assertEquals($request->getMethod(), 'PATCH');
        $this->assertEquals($request->getUrl(), 'http://url/api/i18n-string');
        $this->assertEquals(
            ['entities' => \json_encode([$string->toArray()])],
            $request->getBodyParams()
        );
        $this->assertTrue($result);
    }

    public function testUpdateNoTransportSet()
    {
        $translate = new Translate([Translate::OPTION_BASEURL => 'http://url']);

        $this->expectException(TranslateException::class);

        $translate->update(new I18nString());
    }

    public function testDeleteNoTransportSet()
    {
        $translate = new Translate([Translate::OPTION_BASEURL => 'http://url']);

        $this->expectException(TranslateException::class);

        $translate->delete(new I18nString());
    }

    public function testDeleteWhenGivingStringParameter()
    {
        $translate = new Translate([Translate::OPTION_BASEURL => 'http://url']);

        $request = new RequestDescriptor();
        $flag = null;

        $transport = $this->createMock(SyncTransportInterface::class);
        $transport->expects($this->once())->method('send')->willReturnCallback(
            function (RequestDescriptor $requestDescriptor, $mFlag) use (&$request, &$flag, $transport) {
                $request = $requestDescriptor;
                $flag = $mFlag;
                return (new ResponseDescriptor())->setBody(json_encode(true));
            }
        );

        $translate->setTransport($transport);

        $result = $translate->delete('MY_KEY');

        $this->assertEquals($request->getMethod(), 'DELETE');
        $this->assertEquals($request->getUrl(), 'http://url/api/i18n-string');
        $this->assertEquals(
            ['params' => \json_encode(['key' => 'MY_KEY'])],
            $request->getBodyParams()
        );
        $this->assertTrue($result);
    }

    public function testDeleteWhenGivingIntegerParameter()
    {
        $translate = new Translate([Translate::OPTION_BASEURL => 'http://url']);

        $request = new RequestDescriptor();
        $flag = null;

        $transport = $this->createMock(SyncTransportInterface::class);
        $transport->expects($this->once())->method('send')->willReturnCallback(
            function (RequestDescriptor $requestDescriptor, $mFlag) use (&$request, &$flag, $transport) {
                $request = $requestDescriptor;
                $flag = $mFlag;
                return (new ResponseDescriptor())->setBody(json_encode(true));
            }
        );

        $translate->setTransport($transport);

        $result = $translate->delete(1);

        $this->assertEquals($request->getMethod(), 'DELETE');
        $this->assertEquals($request->getUrl(), 'http://url/api/i18n-string');
        $this->assertEquals(
            ['params' => \json_encode(['id' => 1])],
            $request->getBodyParams()
        );
        $this->assertTrue($result);
    }

    public function testDeleteWhenGivingI18nStringParameter()
    {
        $translate = new Translate([Translate::OPTION_BASEURL => 'http://url']);

        $request = new RequestDescriptor();
        $flag = null;

        $transport = $this->createMock(SyncTransportInterface::class);
        $transport->expects($this->once())->method('send')->willReturnCallback(
            function (RequestDescriptor $requestDescriptor, $mFlag) use (&$request, &$flag, $transport) {
                $request = $requestDescriptor;
                $flag = $mFlag;
                return (new ResponseDescriptor())->setBody(json_encode(true));
            }
        );

        $translate->setTransport($transport);

        $result = $translate->delete($this->getValidI18nString()->setId(2));

        $this->assertEquals($request->getMethod(), 'DELETE');
        $this->assertEquals($request->getUrl(), 'http://url/api/i18n-string');
        $this->assertEquals(
            ['params' => \json_encode(['id' => 2])],
            $request->getBodyParams()
        );
        $this->assertTrue($result);
    }
    public function testDeleteWithInvalidParameter()
    {
        $translate = new Translate([Translate::OPTION_BASEURL => 'http://url']);

        $transport = $this->createMock(SyncTransportInterface::class);
        $translate->setTransport($transport);

        $this->expectException(TranslateException::class, null, 400);

        $translate->delete(new \stdClass());
    }

    public function testSearchNoTransportSet()
    {
        $translate = new Translate([Translate::OPTION_BASEURL => 'http://url']);

        $this->expectException(TranslateException::class);
        //$this->setExpectedExceptionMessage('Transport has to be set');

        $translate->search(Pattern::contains('fake-content'));
    }

    public function testSearch()
    {
        $translate = new Translate([Translate::OPTION_BASEURL => 'http://url']);

        $request = new RequestDescriptor();

        $data = $this->getValidI18nString()->toArray();
        $string = new I18nString($data);

        $transport = $this->createMock(SyncTransportInterface::class);
        $transport->expects($this->once())->method('send')->willReturnCallback(
            function (RequestDescriptor $requestDescriptor) use (&$request, $transport, $data) {
                $request = $requestDescriptor;
                return (new ResponseDescriptor())->setBody(json_encode([$data]));
            }
        );

        $translate->setTransport($transport);

        $result = $translate->search(Pattern::equals('Content'));

        $this->assertEquals($request->getMethod(), 'GET');
        $this->assertEquals($request->getUrl(), 'http://url/api/i18n-string?content=Content');

        $this->assertEquals($result, [$string]);
    }

    public function testFindWithoutTranportSet()
    {
        $translate = new Translate([Translate::OPTION_BASEURL => 'http://url']);

        $this->expectException(TranslateException::class);
        //$this->setExpectedExceptionMessage('Transport has to be set');

        $translate->find('KEY');
    }

    public function testFindWithOnlyTheKeyParameter()
    {
        $translate = new Translate([Translate::OPTION_BASEURL => 'http://url']);

        $request = new RequestDescriptor();

        $data = $this->getValidI18nString()->toArray();
        $string = new I18nString($data);

        $transport = $this->createMock(SyncTransportInterface::class);
        $transport->expects($this->once())->method('send')->willReturnCallback(
            function (RequestDescriptor $requestDescriptor) use (&$request, $data) {
                $request = $requestDescriptor;
                return (new ResponseDescriptor())->setBody(json_encode([$data]));
            }
        );

        $translate->setTransport($transport);

        $result = $translate->find('KEY');

        $this->assertEquals($request->getMethod(), 'GET');
        $this->assertEquals($request->getUrl(), 'http://url/api/i18n-string?key=KEY');

        $this->assertEquals($result, new ArrayCollection([$string]));
    }

    public function testFindWithOnlyTheKeyAndLangParameter()
    {
        $translate = new Translate([Translate::OPTION_BASEURL => 'http://url']);

        $request = new RequestDescriptor();

        $data = $this->getValidI18nString()->toArray();
        $string = new I18nString($data);

        $transport = $this->createMock(SyncTransportInterface::class);
        $transport->expects($this->once())->method('send')->willReturnCallback(
            function (RequestDescriptor $requestDescriptor) use (&$request, $data) {
                $request = $requestDescriptor;
                return (new ResponseDescriptor())->setBody(json_encode([$data]));
            }
        );

        $translate->setTransport($transport);

        $result = $translate->find('KEY', 'fr_FR');

        $this->assertEquals($request->getMethod(), 'GET');
        $this->assertEquals($request->getUrl(), 'http://url/api/i18n-string?key=KEY&lang=fr_FR');

        $this->assertEquals($result, new ArrayCollection([$string]));
    }

    public function testFindWithAllParametersSet()
    {
        $translate = new Translate([Translate::OPTION_BASEURL => 'http://url']);

        $request = new RequestDescriptor();

        $data = $this->getValidI18nString()->toArray();
        $string = new I18nString($data);

        $transport = $this->createMock(SyncTransportInterface::class);
        $transport->expects($this->once())->method('send')->willReturnCallback(
            function (RequestDescriptor $requestDescriptor) use (&$request, $data) {
                $request = $requestDescriptor;
                return (new ResponseDescriptor())->setBody(json_encode([$data]));
            }
        );

        $translate->setTransport($transport);

        $result = $translate->find('KEY', 'fr_FR', '/');

        $this->assertEquals($request->getMethod(), 'GET');
        $url = 'http://url/api/i18n-string?key=KEY&lang=fr_FR&namespace=' . urlencode('/');
        $this->assertEquals($request->getUrl(), $url);

        $this->assertEquals($result, $string);
    }

    public function testDeleteWhenGivingPatternParameter()
    {
        $translate = new Translate([Translate::OPTION_BASEURL => 'http://url']);

        $request = new RequestDescriptor();
        $flag = null;

        $transport = $this->createMock(SyncTransportInterface::class);
        $transport->expects($this->once())->method('send')->willReturnCallback(
            function (RequestDescriptor $requestDescriptor, $mFlag) use (&$request, &$flag, $transport) {
                $request = $requestDescriptor;
                $flag = $mFlag;
                return (new ResponseDescriptor())->setBody(json_encode(true));
            }
        );

        $translate->setTransport($transport);

        $result = $translate->delete(Pattern::equals('my-content'));

        $this->assertEquals($request->getMethod(), 'DELETE');
        $this->assertEquals($request->getUrl(), 'http://url/api/i18n-string');
        $this->assertEquals(
            ['params' => \json_encode(['pattern' => 'my-content'])],
            $request->getBodyParams()
        );
        $this->assertTrue($result);
    }

    public function testLangAccessors()
    {
        $client = new Translate();
        $client->setLang('fr_FR');

        $this->assertEquals('fr_FR', $client->getLang());
        $this->assertAttributeEquals($client->getLang(), 'lang', $client);
    }

    public function testResponseAccessors()
    {
        $client = new Translate();
        $response = $this->getMockBuilder(ResponseInterface::class)->getMock();
        $client->setResponse($response);

        $this->assertEquals($response, $client->getResponse());
        $this->assertAttributeEquals($client->getResponse(), 'response', $client);
    }

    public function testDomainAccessors()
    {
        $client = new Translate();
        $client->setDomain('/a/b/c');

        $this->assertEquals('/a/b/c', $client->getDomain());
        $this->assertAttributeEquals($client->getDomain(), 'domain', $client);
    }

    public function testGetClientWhenItHasNotBeenSet()
    {
        $this->expectException(TranslateException::class);
        //$this->setExpectedExceptionMessage('Client has to be set before using it!');
        Translate::getClient();
    }

    public function testGetClientWhenItHasBeenSet()
    {
        $fakeClient = $this->getMockBuilder(Translate::class)->disableOriginalConstructor()->getMock();
        Translate::setClient($fakeClient);

        $result = Translate::getClient();

        $this->assertInstanceOf(Translate::class, $result);
        $this->assertEquals($fakeClient, $result);
    }

    public function testSetClientWithoutLogger()
    {
        $fakeClient = $this->getMockBuilder(Translate::class)->disableOriginalConstructor()->getMock();

        $set = Translate::setClient($fakeClient);
        $this->assertInstanceOf(Translate::class, $set);

        $this->assertEquals($fakeClient, Translate::getClient());
        $this->assertAttributeEquals(Translate::getClient(), 'client', Translate::class);
    }

    public function testSetLogger()
    {
        $fakeLogger = $this->getMockBuilder(Logger::class)->getMock();

        $translate = new Translate();
        $set = $translate->setLogger($fakeLogger);

        $this->assertEquals($translate, $set);
        $this->assertAttributeEquals($fakeLogger, 'logger', $translate);
    }

    public function testGetTranslationsException()
    {
        $fixtureConfig = [];

        $fixtureDomain = 'domain';
        $fixtureLang = 'fr_FR';

        $this->expectException(TranslateException::class);

        $translate = $this->getMockBuilder(Translate::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getConfig'])
            ->getMock();

        $translate->expects($this->once())
            ->method('getConfig')
            ->willReturn($fixtureConfig);

        $this->invokeNonPublicMethod($translate, 'getTranslations', [$fixtureDomain, $fixtureLang]);
    }

    public function testGetTranslationsWithPath()
    {
        $expectedKeys = [
            'KEY' => 'Value'
        ];

        $fixtureConfig = [
            'translations_path' => dirname(__DIR__) . '/data/translate/one/',
        ];


        $fixtureDomain = 'domain';
        $fixtureLang = 'fr_FR';

        $translate = $this->getMockBuilder(Translate::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getConfig'])
            ->getMock();

        $translate->expects($this->once())
            ->method('getConfig')
            ->willReturn($fixtureConfig);

        $this->assertEquals($expectedKeys, $this->invokeNonPublicMethod($translate, 'getTranslations', [$fixtureDomain, $fixtureLang]));
    }

    public function testGetTranslationsWithLocalFile()
    {
        $expectedKeys = [
            'KEY' => 'Value'
        ];

        $fixtureConfig = [
            'localTranslationsFile' => dirname(__DIR__) . '/data/translate/one/domain/fr_FR.php',
        ];


        $fixtureDomain = 'domain';
        $fixtureLang = 'fr_FR';

        $translate = $this->getMockBuilder(Translate::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getConfig'])
            ->getMock();

        $translate->expects($this->once())
            ->method('getConfig')
            ->willReturn($fixtureConfig);

        $this->assertEquals($expectedKeys, $this->invokeNonPublicMethod($translate, 'getTranslations', [$fixtureDomain, $fixtureLang]));
    }

    /**
     * @depends testGetTranslationsWithLocalFile
     * @depends testGetTranslationsWithPath
     * @depends testGetTranslationsException
     */
    public function testTranslateNotFound()
    {
        $fixtureDomain = '/toto';
        $fixtureLang = 'fr_FR';
        $fixtureKey = 'Hello';

        /** @var Translate|MockObject $translate */
        $translate = $this->getMockBuilder(Translate::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getTranslations', 'domain', 'lang'])
            ->getMock();

        $translate->expects($this->once())
            ->method('domain')
            ->with($fixtureDomain)
            ->willReturn($fixtureDomain);

        $translate->expects($this->once())
            ->method('lang')
            ->with($fixtureLang)
            ->willReturn($fixtureLang);

        $translate->expects($this->once())
            ->method('getTranslations')
            ->with($fixtureDomain, $fixtureLang)
            ->willReturn([]);

        $this->assertEquals($fixtureKey, $translate->translate($fixtureKey, $fixtureDomain, $fixtureLang));
    }

    /**
     * @depends testGetTranslationsWithLocalFile
     * @depends testGetTranslationsWithPath
     * @depends testGetTranslationsException
     */
    public function testTranslate()
    {
        $fixtureDomain = '/toto';
        $fixtureLang = 'fr_FR';
        $fixtureKey = 'Hello';
        $expected = 'Bonjour';

        $fixtureTranslation = [
            'Hello' => $expected
        ];

        /** @var Translate|MockObject $translate */
        $translate = $this->getMockBuilder(Translate::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getTranslations', 'domain', 'lang'])
            ->getMock();

        $translate->expects($this->once())
            ->method('domain')
            ->with($fixtureDomain)
            ->willReturn($fixtureDomain);

        $translate->expects($this->once())
            ->method('lang')
            ->with($fixtureLang)
            ->willReturn($fixtureLang);

        $translate->expects($this->once())
            ->method('getTranslations')
            ->with($fixtureDomain, $fixtureLang)
            ->willReturn($fixtureTranslation);

        $this->assertEquals($expected, $translate->translate($fixtureKey, $fixtureDomain, $fixtureLang));
    }

    public function testTranslateWithFallbackLanguage()
    {
        $fixtureDomain = '/toto';
        $fixtureLang = 'fr_FR';
        $fallbackLang =  'en_GB';
        $fixtureKey = 'Hello';
        $expected = 'Bonjour';

        $fixtureTranslation = [
            'Hello' => $expected
        ];

        /** @var Translate|MockObject $translate */
        $translate = $this->getMockBuilder(Translate::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getTranslations', 'domain', 'lang', 'getLogger', 'getConfig'])
            ->getMock();

        $translate->expects($this->once())
            ->method('getConfig')
            ->willReturn(['default-language' => $fallbackLang]);


        $notif = new Notification([
            'message' => 'Language is not available for translation',
            'level' => Notification::LVL_INFO,
            'context' => [
                'key' => $fixtureKey,
                'domain' => $fixtureDomain,
                'lang' => $fixtureLang,
                'fallbackLang' => $fallbackLang,
            ]
        ]);

        $fakeLogger = $this->getMockBuilder(Logger::class)->disableOriginalConstructor()->getMock();
        $fakeLogger->expects($this->once())
            ->method('notify')
            ->with($notif);

        $translate->expects($this->exactly(2))
            ->method('getLogger')
            ->willReturn($fakeLogger);

        $translate->expects($this->once())
            ->method('domain')
            ->with($fixtureDomain)
            ->willReturn($fixtureDomain);

        $translate->expects($this->once())
            ->method('lang')
            ->with($fixtureLang)
            ->willReturn($fixtureLang);

        $calls = [];
        $translate->expects($this->exactly(2))
            ->method('getTranslations')
            ->willReturnCallback(function ($domain, $lang) use (&$calls, $fixtureTranslation) {
                $calls[] = [$domain, $lang];

                if (count($calls) === 1) {
                    throw new TranslateException();
                }

                return $fixtureTranslation;
            });

        $this->assertEquals($expected, $translate->translate($fixtureKey, $fixtureDomain, $fixtureLang));
        $this->assertEquals([[$fixtureDomain, $fixtureLang], [$fixtureDomain, $fallbackLang]], $calls);
    }

    /**
     * @depends testGetTranslationsWithLocalFile
     * @depends testGetTranslationsWithPath
     * @depends testGetTranslationsException
     */
    public function testSanitizedKeyTranslate()
    {
        $fixtureDomain = '/toto';
        $fixtureLang = 'fr_FR';
        $fixtureKey = '   Hello ';
        $expected = 'Bonjour';
        $fixtureConfig = [
            'sanitizedKeys' => true
        ];

        $fixtureTranslation = [
            'hello' => $expected
        ];

        /** @var Translate|MockObject $translate */
        $translate = $this->getMockBuilder(Translate::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getTranslations', 'domain', 'lang', 'getConfig'])
            ->getMock();

        $translate->expects($this->once())
            ->method('domain')
            ->with($fixtureDomain)
            ->willReturn($fixtureDomain);

        $translate->expects($this->once())
            ->method('lang')
            ->with($fixtureLang)
            ->willReturn($fixtureLang);

        $translate->expects($this->once())
            ->method('getConfig')
            ->willReturn($fixtureConfig);

        $translate->expects($this->once())
            ->method('getTranslations')
            ->with($fixtureDomain, $fixtureLang)
            ->willReturn($fixtureTranslation);

        $this->assertEquals($expected, $translate->translate($fixtureKey, $fixtureDomain, $fixtureLang));
    }

    public function testDispatcherAccessors()
    {
        $dispatcherMock = $this->getMockBuilder(Dispatcher::class)->getMock();

        $translate = new Translate();
        $translate->setDispatcher($dispatcherMock);

        $this->assertEquals($dispatcherMock, $translate->getDispatcher());
        $this->assertAttributeEquals($translate->getDispatcher(), 'dispatcher', $translate);
    }

    public function testDomainHierarchy()
    {
        $translate = new Translate();

        $class = new \ReflectionClass('Fei\Service\Translate\Client\Translate');
        $method = $class->getMethod('domainHierarchy');

        $this->assertEquals(
            ['/test/sub-test/sub-sub-test', '/test/sub-test', '/test', '/'],
            $method->invokeArgs($translate, ['/test/sub-test/sub-sub-test'])
        );

        $this->assertEquals(
            ['/test', '/'],
            $method->invokeArgs($translate, ['/test'])
        );

        $this->assertEquals(
            ['/'],
            $method->invokeArgs($translate, ['/'])
        );
    }

    public function testValidateI18nString()
    {
        $translate = new Translate([Translate::OPTION_BASEURL => 'http://url']);

        $i18nString = $this->getValidI18nString();
        $res = $this->invokeNonPublicMethod($translate, 'validateI18nString', [$i18nString]);
        $this->assertNull($res);

        $i18nString->setContent('');
        $this->expectException(ValidationException::class);
        //$this->setExpectedExceptionMessage('I18nString entity is not valid: (content: Content cannot be empty)');
        $this->invokeNonPublicMethod($translate, 'validateI18nString', [$i18nString]);
    }

    public function testDomainWithNotADomain()
    {
        $translate = new Translate();

        $class = new \ReflectionClass('Fei\Service\Translate\Client\Translate');
        $method = $class->getMethod('domainHierarchy');

        $this->assertEquals(
            [],
            $method->invokeArgs($translate, [''])
        );

        $this->assertEquals(
            [],
            $method->invokeArgs($translate, [null])
        );

        $this->assertEquals(
            [],
            $method->invokeArgs($translate, ['notadomain'])
        );

        $this->assertEquals(
            [],
            $method->invokeArgs($translate, ['notadomain/test'])
        );
    }

    protected function invokeNonPublicMethod($object, $name, array $args = [])
    {
        $reflection = new \ReflectionClass($object);
        $method = $reflection->getMethod($name);

        return $method->invokeArgs($object, $args);
    }

    private function getValidI18nString()
    {
        return (new I18nString())->setId(1)
            ->setContent('Content')
            ->setLang('fr_FR')
            ->setKey('KEY')
            ->setCreatedAt(new \DateTime())
            ->setNamespace('/domain');
    }

    public function testIsDomain()
    {
        $translate = new Translate();

        $this->assertTrue($this->invokeNonPublicMethod($translate, 'isDomain', ['/a']));
        $this->assertTrue($this->invokeNonPublicMethod($translate, 'isDomain', ['/a/b']));
        $this->assertTrue($this->invokeNonPublicMethod($translate, 'isDomain', ['/a/b/D']));
        $this->assertFalse($this->invokeNonPublicMethod($translate, 'isDomain', ['a']));
        $this->assertFalse($this->invokeNonPublicMethod($translate, 'isDomain', ['a/b']));
    }

    public function testIsLang()
    {
        $translate = new Translate();

        $this->assertTrue($this->invokeNonPublicMethod($translate, 'isLang', ['fr']));
        $this->assertTrue($this->invokeNonPublicMethod($translate, 'isLang', ['en']));
        $this->assertTrue($this->invokeNonPublicMethod($translate, 'isLang', ['fr_FR']));

        $this->assertFalse($this->invokeNonPublicMethod($translate, 'isLang', ['fra']));
        $this->assertFalse($this->invokeNonPublicMethod($translate, 'isLang', ['fr-FR']));
        $this->assertFalse($this->invokeNonPublicMethod($translate, 'isLang', ['fr-fr']));
        $this->assertFalse($this->invokeNonPublicMethod($translate, 'isLang', ['fr_FRA']));
    }

    public function testLockFileExpiredNotReadable()
    {
        $fixtureFile = __DIR__ . '/test.lock';

        $fixtureConfig = [
            'lock_file' => $fixtureFile
        ];

        $translate = $this->getMockBuilder(Translate::class)
            ->onlyMethods(['getConfig'])
            ->disableOriginalConstructor()
            ->getMock();

        $translate->expects($this->once())
            ->method('getConfig')
            ->willReturn($fixtureConfig);

        $this->assertTrue($this->invokeNonPublicMethod($translate, 'lockFileExpired'));
    }

    public function testLockFileExpiredNotExpired()
    {
        $fixtureFile = __DIR__ . '/test.lock';
        file_put_contents($fixtureFile, time() - (24 * 60 * 60) - 1);

        $fixtureConfig = [
            'lock_file' => $fixtureFile
        ];

        $translate = $this->getMockBuilder(Translate::class)
            ->onlyMethods(['getConfig'])
            ->disableOriginalConstructor()
            ->getMock();

        $translate->expects($this->once())
            ->method('getConfig')
            ->willReturn($fixtureConfig);

        $this->assertTrue($this->invokeNonPublicMethod($translate, 'lockFileExpired'));
        unlink($fixtureFile);
    }

    public function testLockFileExpired()
    {
        $fixtureFile = __DIR__ . '/test.lock';
        file_put_contents($fixtureFile, time());

        $fixtureConfig = [
            'lock_file' => $fixtureFile
        ];

        $translate = $this->getMockBuilder(Translate::class)
            ->onlyMethods(['getConfig'])
            ->disableOriginalConstructor()
            ->getMock();

        $translate->expects($this->once())
            ->method('getConfig')
            ->willReturn($fixtureConfig);

        $this->assertFalse($this->invokeNonPublicMethod($translate, 'lockFileExpired'));
        unlink($fixtureFile);
    }

    public function testLockFileExpiredEmptyFile()
    {
        $fixtureFile = __DIR__ . '/test.lock';
        file_put_contents($fixtureFile, '');

        $fixtureConfig = [
            'lock_file' => $fixtureFile
        ];

        $translate = $this->getMockBuilder(Translate::class)
            ->onlyMethods(['getConfig'])
            ->disableOriginalConstructor()
            ->getMock();

        $translate->expects($this->once())
            ->method('getConfig')
            ->willReturn($fixtureConfig);

        $this->assertFalse($this->invokeNonPublicMethod($translate, 'lockFileExpired'));
        unlink($fixtureFile);
    }


    public function testBuildQueryNamespaces()
    {
        $fixtureNamespaces = [
            '/test',
            '/test2',
        ];

        $expected = 'namespaces[]=/test&namespaces[]=/test2';

        $translate = new Translate();

        $this->assertEquals(
            $expected,
            $this->invokeNonPublicMethod($translate, 'buildQueryNamespaces', [$fixtureNamespaces])
        );
    }

    public function testManageUpdateFile()
    {
        $zip = new ZipArchive();
        $zip->open(__DIR__ . '/test.zip', ZipArchive::CREATE);
        file_put_contents(__DIR__ . '/test.json', 'test');
        $zip->addFromString('test.json', file_get_contents(__DIR__ . '/test.json'));
        $zip->close();
        $fixtureData = base64_encode(file_get_contents(__DIR__ . '/test.zip'));

        $fixtureConfig = [
            'translations_path' => __DIR__,
        ];

        $translate = $this->getMockBuilder(Translate::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getConfig'])
            ->getMock();

        $translate->expects($this->once())
            ->method('getConfig')
            ->willReturn($fixtureConfig);

        $this->assertNull($this->invokeNonPublicMethod($translate, 'manageUpdateFile', [$fixtureData]));
        unlink(__DIR__ . '/test.zip');
        unlink(__DIR__ . '/test.json');
    }

    /**
     * @depends testBuildQueryNamespaces
     */
    public function testFetchAllByServer()
    {
        $fixtureNamespace = [];
        $fixtureServer = 'server';

        $fixtureQueryNamespaces = 'queryNamespace';
        $fixtureUrl = 'url';

        $fixtureBodyJson = '["test"]';

        $requestDescriptorMock = $this->createMock(ResponseDescriptor::class);

        $bodyMock = $this->createMock(StreamInterface::class);

        $bodyMock->expects($this->once())
            ->method('getContents')
            ->willReturn($fixtureBodyJson);

        $requestDescriptorMock->expects($this->once())
            ->method('getBody')
            ->willReturn($bodyMock);

        $translate = $this->getMockBuilder(Translate::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['setBaseUrl', 'buildQueryNamespaces', 'buildUrl', 'send', 'manageUpdateFile'])
            ->getMock();

        $translate->expects($this->once())
            ->method('setBaseUrl')
            ->with($fixtureServer);

        $translate->expects($this->once())
            ->method('buildQueryNamespaces')
            ->with($fixtureNamespace)
            ->willReturn($fixtureQueryNamespaces);

        $translate->expects($this->once())
            ->method('buildUrl')
            ->with(Translate::API_TRANSLATE_PATH_UPDATE . '?' . $fixtureQueryNamespaces)
            ->willReturn($fixtureUrl);

        $translate->expects($this->once())
            ->method('send')
            ->willReturn($requestDescriptorMock);

        $translate->expects($this->once())
            ->method('manageUpdateFile')
            ->with(json_decode($fixtureBodyJson, true));

        $this->assertNull(
            $this->invokeNonPublicMethod($translate, 'fetchAllByServer', [$fixtureNamespace, $fixtureServer])
        );
    }

    /**
     * @depends testLockFileExpired
     */
    public function testFetchAllLocked()
    {
        $translate = $this->getMockBuilder(Translate::class)
            ->onlyMethods(['lockFileExpired'])
            ->disableOriginalConstructor()
            ->getMock();

        $translate->expects($this->once())
            ->method('lockFileExpired')
            ->willReturn(false);

        $this->assertNull($translate->fetchAll());
    }

    /**
     * @depends testLockFileExpiredNotExpired
     * @depends testLockFileExpired
     */
    public function testFetchAllNoServer()
    {
        $translate = $this->getMockBuilder(Translate::class)
            ->onlyMethods(['lockFileExpired', 'checkTransport', 'getConfig'])
            ->disableOriginalConstructor()
            ->getMock();

        $translate->expects($this->once())
            ->method('lockFileExpired')
            ->willReturn(true);

        $translate->expects($this->once())
            ->method('checkTransport');

        $translate->expects($this->once())
            ->method('getConfig')
            ->willReturn([]);

        $this->expectException(TranslateException::class);

        $translate->fetchAll();
    }

    /**
     * @depends testLockFileExpired
     * @depends testLockFileExpiredNotReadable
     * @depends testCreateLockFile
     */
    public function testFetchAll()
    {
        $fixtureConfig = [
            'servers' => [
                'server1' => [
                    'namespaces' => ['/test']
                ]
            ],
            'lock_file' => 'test.lock',
        ];

        $translate = $this->getMockBuilder(Translate::class)
            ->onlyMethods(['lockFileExpired', 'checkTransport', 'getConfig', 'fetchAllByServer', 'createLockFile'])
            ->disableOriginalConstructor()
            ->getMock();

        $translate->expects($this->once())
            ->method('lockFileExpired')
            ->willReturn(true);

        $translate->expects($this->once())
            ->method('checkTransport');

        $translate->expects($this->once())
            ->method('getConfig')
            ->willReturn($fixtureConfig);

        $translate->expects($this->once())
            ->method('fetchAllByServer')
            ->with(['/test'], 'server1');

        $translate->expects($this->once())
            ->method('createLockFile')
            ->with('test.lock');

        $this->assertNull($translate->fetchAll());
    }
}
