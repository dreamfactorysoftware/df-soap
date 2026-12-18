<?php

namespace DreamFactory\Core\Soap\Services;

use DreamFactory\Core\Components\Cacheable;
use DreamFactory\Core\Enums\ApiOptions;
use DreamFactory\Core\Enums\VerbsMask;
use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\Exceptions\InternalServerErrorException;
use DreamFactory\Core\Exceptions\NotFoundException;
use DreamFactory\Core\Services\BaseRestService;
use DreamFactory\Core\Soap\Components\NTLMStream;
use DreamFactory\Core\Soap\Components\WsseAuthHeader;
use DreamFactory\Core\Soap\FunctionSchema;
use DreamFactory\Core\System\Components\ExternalUrlException;
use DreamFactory\Core\System\Components\SsrfValidator;
use DreamFactory\Core\Utility\ResourcesWrapper;
use DreamFactory\Core\Utility\ScriptingSetting;
use Illuminate\Support\Facades\Request;
use Log;
use Symfony\Component\HttpFoundation\Response;
use DreamFactory\Core\Soap\Components\SoapClient;
use Arr;
use Str;

/**
 * Class Soap
 *
 * @package DreamFactory\Core\Soap\Services
 */
class Soap extends BaseRestService
{
    use Cacheable;

    /**
     * Reject stream_context options that would disable TLS certificate
     * verification on the WSDL fetch or SOAP request.
     *
     * Without this guard, an admin (or compromised admin account) could
     * configure verify_peer=false / allow_self_signed=true and turn the
     * outbound SOAP traffic into a MITM target.
     *
     * @throws \InvalidArgumentException
     */
    public static function assertSafeStreamContext(array $context): void
    {
        $ssl = $context['ssl'] ?? [];
        if (!is_array($ssl)) {
            return;
        }
        if (array_key_exists('verify_peer', $ssl) && $ssl['verify_peer'] === false) {
            throw new \InvalidArgumentException(
                'SOAP stream_context: ssl.verify_peer=false is not allowed.'
            );
        }
        if (array_key_exists('verify_peer_name', $ssl) && $ssl['verify_peer_name'] === false) {
            throw new \InvalidArgumentException(
                'SOAP stream_context: ssl.verify_peer_name=false is not allowed.'
            );
        }
        if (array_key_exists('allow_self_signed', $ssl) && $ssl['allow_self_signed'] === true) {
            throw new \InvalidArgumentException(
                'SOAP stream_context: ssl.allow_self_signed=true is not allowed.'
            );
        }
    }

    /**
     * Check a WSDL, endpoint or proxy URL with the platform's outbound URL rules
     * (the df-system external URL validator, applying the operator's
     * DF_OUTBOUND_ALLOWED_HOSTS list) and word a refusal for SOAP. The rules and
     * the 400 response are unchanged; only the message is SOAP-specific:
     *
     *   "<subject> must be an http or https URL."   not an http(s) URL
     *   "<subject> host is not valid."              an http(s) URL without a usable host
     *   "<subject> host could not be resolved."     the host name did not resolve
     *   "<subject> host is not allowed."            the address is not accepted
     *
     * @param string $url     The http(s) URL to check.
     * @param string $subject What the URL is: "SOAP WSDL", "SOAP endpoint" or "SOAP proxy".
     *
     * @throws BadRequestException
     */
    public static function assertAllowedOutboundUrl(string $url, string $subject): void
    {
        try {
            SsrfValidator::validateExternalUrl($url, true);
        } catch (BadRequestException $e) {
            throw new BadRequestException(static::outboundRefusalMessage($url, $subject, $e), null, $e);
        }
    }

    /**
     * The SOAP-specific message for a refused WSDL, endpoint or proxy URL.
     *
     * @param string              $url
     * @param string              $subject
     * @param BadRequestException $e The validator's exception.
     *
     * @return string
     */
    protected static function outboundRefusalMessage(string $url, string $subject, BadRequestException $e): string
    {
        // ExternalUrlException carries the reason; an older df-system throws a
        // plain BadRequestException, which keeps the general wording.
        if ($e instanceof ExternalUrlException) {
            switch ($e->getReason()) {
                case ExternalUrlException::REASON_URL:
                    return preg_match('#^https?://#i', $url) === 1
                        ? $subject . ' host is not valid.'
                        : $subject . ' must be an http or https URL.';
                case ExternalUrlException::REASON_RESOLVE:
                    return $subject . ' host could not be resolved.';
            }
        }

        return $subject . ' host is not allowed.';
    }

    /**
     * SoapClient options that name PHP functions or classes for message data (typemap, classmap).
     */
    const HANDLER_OPTIONS = ['typemap', 'classmap'];

    /**
     * While all scripting is disabled for this instance, refuses the SoapClient options typemap and classmap, which
     * name PHP functions and classes that handle message data, and a WSDL other than an http(s) URL or a file in the
     * WSDL storage folder (storage/wsdl).
     *
     * @param mixed $wsdl    The configured WSDL
     * @param mixed $options The configured SoapClient options
     *
     * @throws \DreamFactory\Core\Exceptions\ServiceUnavailableException
     */
    public static function checkConfigAvailable($wsdl, $options): void
    {
        if (!ScriptingSetting::allDisabled()) {
            return;
        }
        foreach (array_keys(is_array($options) ? $options : []) as $key) {
            foreach (static::HANDLER_OPTIONS as $option) {
                if (0 === strcasecmp((string)$key, $option)) {
                    ScriptingSetting::check("The SOAP option $option", 'Remove it from the service options.');
                }
            }
        }
        if (is_string($wsdl) && '' !== $wsdl && 1 !== preg_match('#^https?://#i', $wsdl) &&
            (str_contains($wsdl, '/') || str_contains($wsdl, '\\')) && !static::isStoredWsdl($wsdl)
        ) {
            ScriptingSetting::check(
                'A WSDL other than an http or https URL or a file in the WSDL storage folder',
                'Use an http or https URL, or the name of a file in ' . storage_path('wsdl') . '.'
            );
        }
    }

    /**
     * Whether a WSDL path is an existing file in the WSDL storage folder (storage/wsdl).
     *
     * @param string $path
     *
     * @return bool
     */
    public static function isStoredWsdl(string $path): bool
    {
        $real = realpath($path);
        $root = realpath(storage_path('wsdl'));

        return false !== $real && false !== $root && str_starts_with($real, $root . DIRECTORY_SEPARATOR);
    }

    /**
     * Add the options that turn off HTTP redirects to a stream context array.
     * The 'http' options also apply to https URLs.
     *
     * @param array $context stream_context_create() options
     *
     * @return array
     */
    public static function withoutRedirects(array $context): array
    {
        $http = (isset($context['http']) && is_array($context['http'])) ? $context['http'] : [];
        $http['follow_location'] = 0;
        $http['max_redirects'] = 1;
        $context['http'] = $http;

        return $context;
    }

    /**
     * The check run on each endpoint address before a SOAP request is sent.
     *
     * @param string|null $checkedLocation A configured 'location' that has
     *                                     already been checked, or null.
     *
     * @return callable function (string $location): void
     */
    public static function endpointCheck(?string $checkedLocation): callable
    {
        return static function (string $location) use ($checkedLocation): void {
            if (null !== $checkedLocation && $location === $checkedLocation) {
                return;
            }
            static::assertAllowedOutboundUrl($location, 'SOAP endpoint');
        };
    }

    /**
     * The HTTP status of the last WSDL or schema download, or null when it is
     * not known (a local file, no response, or PHP before 8.4 without NTLM).
     *
     * @return int|null
     */
    public static function lastWsdlResponseStatus(): ?int
    {
        if (null !== NTLMStream::$lastStatus) {
            return NTLMStream::$lastStatus ?: null;
        }
        if (function_exists('http_get_last_response_headers')) {
            return static::statusFromHeaders(http_get_last_response_headers());
        }

        return null;
    }

    /**
     * The status code of the last status line in a list of response headers.
     *
     * @param array|string|null $headers Header lines, as an array or as one string.
     *
     * @return int|null
     */
    public static function statusFromHeaders($headers): ?int
    {
        if (is_string($headers)) {
            $headers = preg_split('/\r?\n/', $headers);
        }
        if (!is_array($headers)) {
            return null;
        }
        $status = null;
        foreach ($headers as $line) {
            if (is_string($line) && preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                $status = (int)$m[1];
            }
        }

        return $status;
    }

    /**
     * The 400 response for a WSDL document that could not be loaded.
     *
     * @param int|null $status HTTP status of the download, when known.
     *
     * @return BadRequestException
     */
    public static function wsdlLoadError(?int $status, ?\Throwable $previous = null): BadRequestException
    {
        if (null !== $status && $status >= 300 && $status < 400) {
            $message = "SOAP WSDL address answered with a redirect (HTTP $status). " .
                'Configure the final WSDL URL; redirects are not followed.';
        } elseif (null !== $status && $status >= 400) {
            $message = "SOAP WSDL could not be loaded (HTTP $status).";
        } else {
            $message = 'SOAP WSDL could not be loaded.';
        }

        return new BadRequestException($message, null, $previous);
    }

    /**
     * The 400 response for a SOAP request that failed at the HTTP level
     * (fault code "HTTP": no connection, a redirect, or an error status with
     * no SOAP fault in the body). SOAP faults returned by the service itself
     * are not handled here.
     *
     * @param \SoapFault $fault
     * @param int|null   $status HTTP status of the response, when known.
     *
     * @return BadRequestException
     */
    public static function endpointRequestError(\SoapFault $fault, ?int $status = null): BadRequestException
    {
        $detail = trim((string)$fault->getMessage());
        if ((null !== $status && $status >= 300 && $status < 400) ||
            0 === stripos($detail, 'Redirection limit reached')) {
            $message = 'SOAP endpoint address answered with a redirect' .
                ((null !== $status) ? " (HTTP $status)" : '') .
                '. Configure the final endpoint URL; redirects are not followed.';
        } else {
            $message = 'SOAP endpoint request failed' .
                ((null !== $status) ? " (HTTP $status)" : '') .
                (('' !== $detail) ? ': ' . rtrim($detail, '.') : '') . '.';
        }

        return new BadRequestException($message, null, $fault);
    }

    /**
     * Whether a SoapFault from creating the client means the WSDL document (or
     * a schema it imports) could not be loaded or parsed.
     *
     * @param \SoapFault $fault
     *
     * @return bool
     */
    public static function isWsdlLoadFault(\SoapFault $fault): bool
    {
        /** @noinspection PhpUndefinedFieldInspection */
        $code = property_exists($fault, 'faultcode') ? $fault->faultcode : null;

        return 'WSDL' === $code || 0 === strpos((string)$fault->getMessage(), 'SOAP-ERROR: Parsing');
    }

    //*************************************************************************
    //* Members
    //*************************************************************************

    /**
     * @var string
     */
    protected $wsdl;
    /**
     * @var SoapClient
     */
    protected $client;
    /**
     * @var \DOMDocument
     */
    protected $dom;
    /**
     * @type bool
     */
    protected $cacheEnabled = false;
    /**
     * @type array
     */
    protected $functions = [];
    /**
     * @type array
     */
    protected $types = [];

    //*************************************************************************
    //* Methods
    //*************************************************************************

    /**
     * Create a new SoapService
     *
     * @param array $settings settings array
     *
     * @throws \DreamFactory\Core\Exceptions\InternalServerErrorException
     */
    public function __construct($settings)
    {
        parent::__construct($settings);
        $config = Arr::get($settings, 'config', []);
        $this->wsdl = Arr::get($config, 'wsdl');
        static::checkConfigAvailable($this->wsdl, Arr::get($config, 'options'));

        // Validate url setup
        if (empty($this->wsdl)) {
            // check for location and uri in options
            if (!isset($config['options']['location']) || !isset($config['options']['uri'])) {
                throw new \InvalidArgumentException('SOAP Services require either a WSDL or both location and URI to be configured.');
            }
        } else {
            // SSRF: if the WSDL is a URL, validate scheme + host before
            // SoapClient fetches it. SoapClient uses libxml under the hood
            // which will follow http(s) URLs to load the WSDL document.
            if (preg_match('#^https?://#i', $this->wsdl) === 1) {
                static::assertAllowedOutboundUrl($this->wsdl, 'SOAP WSDL');
            } elseif ((!str_contains($this->wsdl, '/')) && (!str_contains($this->wsdl, '\\'))) {
                // no directories involved, store it where we want to store it
                if (!empty($storage = storage_path('wsdl'))) {
                    $this->wsdl = rtrim($storage, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $this->wsdl;
                }
            } elseif (false !== $path = realpath($this->wsdl)) {
                // Reject symlink-traversal: the resolved path must stay
                // inside storage_path('wsdl'). Without this, a symlink in
                // the wsdl directory could redirect SoapClient to load a
                // private file on disk.
                $allowedRoot = realpath(storage_path('wsdl'));
                if ($allowedRoot && !str_starts_with($path, $allowedRoot . DIRECTORY_SEPARATOR) && $path !== $allowedRoot) {
                    throw new \InvalidArgumentException(
                        'WSDL path resolves outside the allowed storage directory.'
                    );
                }
                $this->wsdl = $path;
            }
        }
        $options = Arr::get($config, 'options', []);
        if (!is_array($options)) {
            $options = [];
        } else {
            foreach ($options as $key => $value) {
                if (!is_numeric($value)) {
                    if (is_string($value) && defined($value)) {
                        $options[$key] = constant($value);
                    }
                    if (0 === strcasecmp($key, 'stream_context')) {
                        // Need to make a stream context out of an array of options
                        if (is_string($value)) {
                            // try to convert json to array
                            $value = json_decode(stripslashes($value), true);
                        }
                        if (!is_array($value)) {
                            throw new \InvalidArgumentException('SOAP Services stream_context must be a valid array (or JSON object) of parameters.');
                        }
                        // Reject TLS-verification bypass options. Without
                        // this an admin (or compromised admin account)
                        // could disable certificate validation on WSDL
                        // fetch and SOAP request, enabling MITM.
                        self::assertSafeStreamContext($value);
                        $context = stream_context_create(static::withoutRedirects($value));
                        unset($options[$key]);
                        $options['stream_context'] = $context;
                    }
                }
            }
        }
        // WSDL downloads and SOAP requests go to the configured or documented
        // address only; HTTP redirects are not followed.
        if (!isset($options['stream_context']) || !is_resource($options['stream_context'])) {
            $options['stream_context'] = stream_context_create(static::withoutRedirects([]));
        }

        // The 'location' option is the endpoint the SOAP request is sent to.
        // In non-WSDL mode it fully determines the outbound target, and even
        // with a WSDL it overrides the address from the document. Validate its
        // scheme + host the same way the WSDL URL is validated above.
        $checkedLocation = null;
        if (isset($options['location']) && is_string($options['location'])
            && preg_match('#^https?://#i', $options['location']) === 1) {
            static::assertAllowedOutboundUrl($options['location'], 'SOAP endpoint');
            $checkedLocation = $options['location'];
        }

        // 'proxy_host' routes the outbound SOAP request through an HTTP proxy.
        // An internal address here is the same SSRF class as 'location', so
        // validate it too. It is a bare host, so wrap it in a scheme first.
        if (isset($options['proxy_host']) && is_string($options['proxy_host'])) {
            static::assertAllowedOutboundUrl('http://' . $options['proxy_host'], 'SOAP proxy');
        }

        $this->cacheEnabled = array_get_bool($config, 'cache_enabled');
        $this->cacheTTL = intval(Arr::get($config, 'cache_ttl', \Config::get('df.default_cache_ttl')));

        try {
            if (function_exists('http_clear_last_response_headers')) {
                http_clear_last_response_headers();
            }
            NTLMStream::$lastStatus = null;
            try {
                $this->client = new SoapClient($this->wsdl, $options);
            } catch (\SoapFault $fault) {
                if (!empty($this->wsdl) && static::isWsdlLoadFault($fault)) {
                    Log::info('SOAP service ' . $this->name . ': WSDL not loaded: ' . $fault->getMessage());
                    throw static::wsdlLoadError(static::lastWsdlResponseStatus(), $fault);
                }
                throw $fault;
            } finally {
                NTLMStream::$lastStatus = null;
            }
            // Without a 'location' option the endpoint address comes from the
            // WSDL document; it gets the same outbound URL check before use.
            $this->client->setLocationCheck(static::endpointCheck($checkedLocation));
//            $this->dom = new \DOMDocument();
//            if (!empty($this->wsdl)) {
//                $this->dom->load($this->wsdl);
//                $this->dom->preserveWhiteSpace = false;
//            }
            $queries = Request::query();
            $headers = Arr::get($config, 'headers');
            $wsseUsernameToken = Arr::get($config, 'wsse_username_token');
            $soapHeaders = null;

            if (!empty($headers)) {
                foreach ($headers as $header) {
                    $headerType = Arr::get($header, 'type', 'generic');
                    switch ($headerType) {
                        case 'wsse':
                            $data = (is_null($header) || !is_array($header)) ? [] : $header;

                            if (Arr::get($data, 'name') == 'username'){
                                $username = Arr::get($data, 'data');
                            } elseif (Arr::get($data, 'name') == 'password'){
                                $password = Arr::get($data, 'data');
                            }

                            if (!empty($username) && !empty($password)) {
                                    $soapHeaders[] = new WsseAuthHeader($username, $password, $wsseUsernameToken);
                            }

                            break;
                        default:
                            $data = Arr::get($header, 'data', '{}');
                            if (Str::contains($data, 'df:')) {
                                $param = Str::after($data, 'df:');
                                $data = $queries[$param] ?? '';
                            } else {
                                $data = json_decode(stripslashes($data), true);
                                $data = (is_null($data) || !is_array($data)) ? [] : $data;
                            }
                            $namespace = Arr::get($header, 'namespace');
                            $name = Arr::get($header, 'name');
                            $mustUnderstand = Arr::get($header, 'mustunderstand', false);
                            $actor = Arr::get($header, 'actor');

                            if (!empty($namespace) && !empty($name) && !empty($data)) {
                                $soapHeaders[] = new \SoapHeader($namespace, $name, $data, $mustUnderstand, $actor);
                            }
                    }
                }
                if (!empty($soapHeaders)) {
                    $this->client->__setSoapHeaders($soapHeaders);
                }
            }
        } catch (BadRequestException $ex) {
            throw $ex;
        } catch (\Exception $ex) {
            throw new InternalServerErrorException("Unexpected SOAP Service Exception:\n{$ex->getMessage()}");
        }
    }

    public function getResources()
    {
        $refresh = $this->request->getParameterAsBool(ApiOptions::REFRESH);
        $result = $this->getFunctions($refresh);
        $resources = [];
        foreach ($result as $function) {
            $access = $this->getPermissions($function->name);
            if (!empty($access)) {
                $out = $function->toArray();
                $out['access'] = VerbsMask::maskToArray($access);
                $resources[] = $out;
            }
        }

        return $resources;
    }

    /**
     * @param bool $refresh
     *
     * @return FunctionSchema[]
     */
    public function getFunctions($refresh = false)
    {
        if ($refresh ||
            (empty($this->functions) &&
                (null === $this->functions = $this->getFromCache('functions')))
        ) {
            $functions = $this->client->__getFunctions();
            $structures = $this->getTypes($refresh);
            $names = [];
            foreach ($functions as $function) {
                $schema = new FunctionSchema($function);
                $schema->requestFields = $structures[$schema->requestType] ?? null;
                $schema->responseFields = $structures[$schema->responseType] ?? null;
                $names[strtolower($schema->name)] = $schema;
            }
            ksort($names);
            $this->functions = $names;
            $this->addToCache('functions', $this->functions, true);
        }

        return $this->functions;
    }

    /**
     * @param bool $refresh
     *
     * @return FunctionSchema[]
     */
    public function getTypes($refresh = false)
    {
        if ($refresh ||
            (empty($this->types) &&
                (null === $this->types = $this->getFromCache('types')))
        ) {
            $types = $this->client->__getTypes();
            // first pass, build name-value pairs for easier lookups
            $structures = [];
            foreach ($types as $type) {
                if (0 === substr_compare($type, 'struct ', 0, 7)) {
                    // declared as "struct type { data_type field; ...}
                    $type = substr($type, 7);
                    $name = strstr($type, ' ', true);
                    $type = trim(strstr($type, ' '), "{} \t\n\r\0\x0B");
                    if (false !== stripos($type, ' complexObjectArray;')) {
                        // declared as "type complexObjectArray"
                        $type = strstr(trim($type), ' complexObjectArray;', true);
                        $structures[$name] = [$type];
                    } else {
                        $parameters = [];
                        foreach (explode(';', $type) as $param) {
                            // declared as "type data_type"
                            $parts = explode(' ', trim($param));
                            if (count($parts) > 1) {
                                $parameters[trim($parts[1])] = trim($parts[0]);
                            }
                        }
                        $structures[$name] = $parameters;
                    }
                } else {
                    // declared as "type data_type"
                    $parts = explode(' ', $type);
                    if (count($parts) > 1) {
                        $structures[$parts[1]] = $parts[0];
                    }
                }
            }
            foreach ($structures as $name => &$type) {
                if (is_array($type)) {
                    if ((1 === count($type)) && isset($type[0])) {
                        $type = $type[0];
                        // array of type
                        if (array_key_exists($type, $structures)) {
                            $type = ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/' . $type]];
                        } else {
                            // convert simple types to swagger types
                            $newType = static::soapType2ApiDocType($type);
                            $type = ['type' => 'array', 'items' => $newType];
                        }
                    } else {
                        // array of field definitions
                        foreach ($type as $fieldName => &$fieldType) {
                            if (array_key_exists($fieldType, $structures)) {
                                $fieldType = ['$ref' => '#/components/schemas/' . $fieldType];
                            } else {
                                // convert simple types to swagger types
                                $newType = static::soapType2ApiDocType($fieldType);
                                $fieldType = $newType;
                            }
                        }
                        $type = ['type' => 'object', 'properties' => $type];
                    }
                } else {
                    if (array_key_exists($type, $structures)) {
                        $type = ['$ref' => '#/components/schemas/' . $type];
                    } else {
                        // convert simple types to swagger types
                        $newType = static::soapType2ApiDocType($type);
                        $type = $newType;
                    }
                }
            }

            ksort($structures);
            $this->types = $structures;
            $this->addToCache('types', $this->types, true);
        }

        return $this->types;
    }

    /**
     *
     */
    public function refreshTableCache()
    {
        $this->removeFromCache('functions');
        $this->functions = [];
        $this->removeFromCache('types');
        $this->types = [];
    }

    /**
     * @param string $name       The name of the function to check
     * @param bool   $returnName If true, the function name is returned instead of TRUE
     *
     * @throws \InvalidArgumentException
     * @return bool|string
     */
    public function doesFunctionExist($name, $returnName = false)
    {
        if (empty($name)) {
            throw new \InvalidArgumentException('Function name cannot be empty.');
        }

        //  Build the lower-cased table array
        $functions = $this->getFunctions(false);

        //	Search normal, return real name
        $ndx = strtolower($name);
        if (isset($functions[$ndx])) {
            return $returnName ? $functions[$ndx]->name : true;
        }

        return false;
    }

    protected function getEventName()
    {
        if (!empty($this->resourcePath)) {
            return parent::getEventName() . '.' . str_replace('/', '.', trim($this->resourcePath, '/'));
        }

        return parent::getEventName();
    }

    /**
     * Runs pre process tasks/scripts
     */
    protected function preProcess()
    {
        $this->checkPermission($this->getRequestedAction(), $this->name);

        parent::preProcess();
    }

    protected function formatPayload(&$payload)
    {
        if (!is_array($payload)) {
            return;
        }
        foreach ($payload as $key => &$value) {
            if (is_array($value)) {
                if (0 === strcasecmp('soapvar', $key)) {
                    $data = Arr::get($value, 'data');
                    if ($encoding = Arr::get($value, 'encoding')) {
                        // see if there is a constant usage
                        if (!is_numeric($encoding)) {
                            if (defined($encoding)) {
                                $encoding = constant($encoding);
                            }
                        }
                    } else {
                        // attempt to determine it
                        switch (gettype($data)) {
                            case 'array':
                                $encoding = SOAP_ENC_ARRAY;
                                break;
                            case 'object':
                                $encoding = SOAP_ENC_OBJECT;
                                break;
                            case 'boolean':
                                $encoding = XSD_BOOLEAN;
                                break;
                            case 'double':
                                $encoding = XSD_DOUBLE;
                                break;
                            case 'integer':
                                $encoding = XSD_INTEGER;
                                break;
                            case 'string':
                                $encoding = XSD_STRING;
                                break;
                        }
                    }

                    $payload = new \SoapVar(
                        $data,
                        $encoding,
                        Arr::get($value, 'type_name'),
                        Arr::get($value, 'type_namespace'),
                        Arr::get($value, 'node_name'),
                        Arr::get($value, 'node_namespace')
                    );
                } else {
                    $this->formatPayload($value);
                }
            }
        }
    }

    /**
     * @param $function
     * @param $payload
     *
     * @return mixed
     * @throws \DreamFactory\Core\Exceptions\NotFoundException
     * @throws InternalServerErrorException
     */
    protected function callFunction($function, $payload)
    {
        if (false === ($function = $this->doesFunctionExist($function, true))) {
            throw new NotFoundException("Function '$function' does not exist on this service.");
        }

        if (is_array($payload)) {
            $this->formatPayload($payload);
        }
        try {
            $result = $this->client->$function($payload);
            $result = static::object2Array($result);

            // debugging help
            if ($last = $this->client->__getLastRequest()) {
                Log::debug($this->name . ' last SOAP request: ' . $last);
            }
            if ($lastHeaders = $this->client->__getLastRequestHeaders()) {
                Log::debug($this->name . ' last SOAP request headers: ' . $lastHeaders);
            }
            if ($last = $this->client->__getLastResponse()) {
                Log::debug($this->name . ' last SOAP response: ' . $last);
            }
            if ($lastHeaders = $this->client->__getLastResponseHeaders()) {
                Log::debug($this->name . ' last SOAP response headers: ' . $lastHeaders);
            }

            return $result;
        } catch (\SoapFault $e) {
            // debugging help
            if ($last = $this->client->__getLastRequest()) {
                Log::debug($this->name . ' failed SOAP request: ' . $last);
            }
            if ($lastHeaders = $this->client->__getLastRequestHeaders()) {
                Log::debug($this->name . ' failed SOAP request headers: ' . $lastHeaders);
            }

            /** @noinspection PhpUndefinedFieldInspection */
            $faultCode = (property_exists($e, 'faultcode') ? $e->faultcode : $e->getCode());
            if ('HTTP' === $faultCode) {
                Log::info($this->name . ' SOAP request failed: ' . $e->getMessage());
                throw static::endpointRequestError(
                    $e,
                    static::statusFromHeaders($this->client->__getLastResponseHeaders())
                );
            }
            $errorCode = Response::HTTP_INTERNAL_SERVER_ERROR;
            // Fault code can be a string.
            if (is_numeric($faultCode) && !str_contains($faultCode, '.')) {
                $errorCode = $faultCode;
            }
            throw new InternalServerErrorException($e->getMessage() . ' [Fault code:' . $faultCode . ']', $errorCode);
        }
    }

    /**
     * {@inheritdoc}
     */
    protected function handleGet()
    {
        if (empty($this->resource)) {
            return parent::handleGET();
        }

        $result = $this->callFunction($this->resource, $this->request->getParameters());

        $asList = $this->request->getParameterAsBool(ApiOptions::AS_LIST);
        $idField = $this->request->getParameter(ApiOptions::ID_FIELD, static::getResourceIdentifier());
        $result = ResourcesWrapper::cleanResources($result, $asList, $idField, ApiOptions::FIELDS_ALL, !empty($meta));

        return $result;
    }

    /**
     * {@inheritdoc}
     */
    protected function handlePost()
    {
        if (empty($this->resource)) {
            // not currently supported, maybe batch opportunity?
            return false;
        }

        $result = $this->callFunction($this->resource, $this->request->getPayloadData());

        $asList = $this->request->getParameterAsBool(ApiOptions::AS_LIST);
        $idField = $this->request->getParameter(ApiOptions::ID_FIELD, static::getResourceIdentifier());
        $result = ResourcesWrapper::cleanResources($result, $asList, $idField, ApiOptions::FIELDS_ALL, !empty($meta));

        return $result;
    }

    /**
     * {@inheritdoc}
     */
    protected function getApiDocPaths()
    {
        $capitalized = camelize($this->name);

        $paths = [
            '/' => [
                'get' => [
                    'summary'     => 'Get resources for this service.',
                    'operationId' => 'get' . $capitalized . 'Resources',
                    'description' => 'Return an array of the resources available.',
                    'parameters'  => [
                        ApiOptions::documentOption(ApiOptions::AS_LIST),
                        ApiOptions::documentOption(ApiOptions::AS_ACCESS_LIST),
                        ApiOptions::documentOption(ApiOptions::INCLUDE_ACCESS),
                        ApiOptions::documentOption(ApiOptions::REFRESH),
                    ],
                    'responses'   => [
                        '200' => ['$ref' => '#/components/responses/SoapResponse']
                    ],
                ],
            ],
        ];
        foreach ($this->getFunctions() as $resource) {
            // Normalize the function name to match what the API actually accepts:
            // Convert to lowercase and remove underscores
            $normalizedName = str_replace('_', '', strtolower($resource->name));
            $paths['/' . $normalizedName] = [
                'post' => [
                    'summary'     => 'call the ' . $resource->name . ' operation.',
                    'description' => is_null($resource->description) ? '' : $resource->description,
                    'operationId' => 'call' . $capitalized . $resource->name,
                    'requestBody' => [
                        '$ref' => '#/components/requestBodies/' . $resource->requestType
                    ],
                    'responses'   => [
                        '200' => ['$ref' => '#/components/responses/' . $resource->responseType]
                    ],
                ],
            ];
        }

        return $paths;
    }

    protected function getApiDocRequests()
    {
        $requests = [];
        foreach ($this->getFunctions() as $resource) {
            $requests[$resource->requestType] = [
                'description' => $resource->requestType . ' Request',
                'content'     => [
                    'application/json' => [
                        'schema' => ['$ref' => '#/components/schemas/' . $resource->requestType]
                    ],
                    'application/xml'  => [
                        'schema' => ['$ref' => '#/components/schemas/' . $resource->requestType]
                    ],
                ],
            ];
        }

        return $requests;
    }

    protected function getApiDocResponses()
    {
        $responses = [
            'SoapResponse' => [
                'description' => 'SOAP Response',
                'content'     => [
                    'application/json' => [
                        'schema' => ['$ref' => '#/components/schemas/SoapResponse']
                    ],
                    'application/xml'  => [
                        'schema' => ['$ref' => '#/components/schemas/SoapResponse']
                    ],
                ],
            ],
        ];

        foreach ($this->getFunctions() as $resource) {
            $responses[$resource->responseType] = [
                'description' => $resource->responseType . ' Response',
                'content'     => [
                    'application/json' => [
                        'schema' => ['$ref' => '#/components/schemas/' . $resource->responseType]
                    ],
                    'application/xml'  => [
                        'schema' => ['$ref' => '#/components/schemas/' . $resource->responseType]
                    ],
                ],
            ];
        }

        return $responses;
    }

    protected function getApiDocSchemas()
    {
        $wrapper = ResourcesWrapper::getWrapper();

        $models = [
            'SoapResponse' => [
                'type'       => 'object',
                'properties' => [
                    $wrapper => [
                        'type'        => 'array',
                        'description' => 'Array of system records.',
                        'items'       => [
                            '$ref' => '#/components/schemas/SoapMethods',
                        ],
                    ],
                ],
            ],
            'SoapMethods'  => [
                'type'       => 'object',
                'properties' => [
                    'name'           => [
                        'type'        => 'string',
                        'description' => 'A URL to the target host.',
                    ],
                    'description'    => [
                        'type'        => 'string',
                        'description' => 'An optional string describing the host designated by the URL.',
                    ],
                    'requestType'    => [
                        'type'        => 'string',
                        'description' => 'An optional string describing the host designated by the URL.',
                    ],
                    'requestFields'  => [
                        'type'        => 'object',
                        'description' => 'An optional string describing the host designated by the URL.',
                    ],
                    'responseType'   => [
                        'type'        => 'string',
                        'description' => 'An optional string describing the host designated by the URL.',
                    ],
                    'responseFields' => [
                        'type'        => 'object',
                        'description' => 'An optional string describing the host designated by the URL.',
                    ],
                    'access'         => [
                        'type'        => 'array',
                        'items'       => ['type' => 'string'],
                        'description' => 'An array of verbs allowed.',
                    ],
                ],
            ],
        ];

        return array_merge($models, $this->getTypes());
    }

    protected static function soapType2ApiDocType($name)
    {
        switch ($name) {
            case 'byte':
                return ['type' => 'number', 'format' => 'int8', 'description' => 'signed 8-bit integer'];
            case 'unsignedByte':
                return ['type' => 'number', 'format' => 'int8', 'description' => 'unsigned 8-bit integer'];
            case 'short':
                return ['type' => 'number', 'format' => 'int16', 'description' => 'signed 16-bit integer'];
            case 'unsignedShort':
                return ['type' => 'number', 'format' => 'int8', 'description' => 'unsigned 16-bit integer'];
            case 'int':
            case 'integer':
            case 'negativeInteger':    // An integer containing only negative values (..,-2,-1)
            case 'nonNegativeInteger': // An integer containing only non-negative values (0,1,2,..)
            case 'nonPositiveInteger':    // An integer containing only non-positive values (..,-2,-1,0)
            case 'positiveInteger': // An integer containing only positive values (1,2,..)
                return ['type' => 'number', 'format' => 'int32', 'description' => 'signed 32-bit integer'];
            case 'unsignedInt':
                return ['type' => 'number', 'format' => 'int32', 'description' => 'unsigned 32-bit integer'];
            case 'long':
                return ['type' => 'number', 'format' => 'int64', 'description' => 'signed 64-bit integer'];
            case 'unsignedLong':
                return ['type' => 'number', 'format' => 'int8', 'description' => 'unsigned 64-bit integer'];
            case 'float':
                return ['type' => 'number', 'format' => 'float', 'description' => 'float'];
            case 'double':
                return ['type' => 'number', 'format' => 'double', 'description' => 'double'];
            case 'decimal':
                return ['type' => 'number', 'description' => 'decimal'];
            case 'string':
                return ['type' => 'string', 'description' => 'string'];
            case 'base64Binary':
                return ['type' => 'string', 'format' => 'byte', 'description' => 'Base64-encoded characters'];
            case 'hexBinary':
                return ['type' => 'string', 'format' => 'binary', 'description' => 'hexadecimal-encoded characters'];
            case 'binary':
                return ['type' => 'string', 'format' => 'binary', 'description' => 'any sequence of octets'];
            case 'boolean':
                return ['type' => 'boolean', 'description' => 'true or false'];
            case 'date':
                return ['type' => 'string', 'format' => 'date', 'description' => 'As defined by full-date - RFC3339'];
            case 'time':
                return ['type' => 'string', 'description' => 'As defined by time - RFC3339'];
            case 'dateTime':
                return [
                    'type'        => 'string',
                    'format'      => 'date-time',
                    'description' => 'As defined by date-time - RFC3339'
                ];
            case 'gYearMonth':
            case 'gYear':
            case 'gMonthDay':
            case 'gDay':
            case 'gMonth':
                return [
                    'type'        => 'string',
                    'format'      => 'date-time',
                    'description' => 'As defined by date-time - RFC3339'
                ];
            case 'duration':
                return [
                    'type'        => 'string',
                    'description' => 'Duration or time interval as specified in the following form "PnYnMnDTnHnMnS".'
                ];
            case 'password':
                return [
                    'type'        => 'string',
                    'format'      => 'password',
                    'description' => 'Used to hint UIs the input needs to be obscured'
                ];
            case 'anySimpleType': // SOAP specific, use swagger's Any Type {} or no type
                return ['description' => 'any simple type'];
            case 'anyType': // SOAP specific, use swagger's Any Type {} or no type
                return ['description' => 'any type'];
            case 'anyURI':
                return ['type' => 'string', 'format' => 'uri', 'description' => 'any valid URI'];
            case 'anyXML': // SOAP specific, use swagger's Any Type {} or no type
            case '<anyXML>': // SOAP specific, use swagger's Any Type {} or no type
                return ['description' => 'any XML'];
            // derived string types
            case 'QName':
            case 'NOTATION':
            case 'normalizedString':
            case 'token':
            case 'language':
            case 'ID':
            case 'IDREF':
            case 'IDREFS':
            case 'ENTITY':
            case 'ENTITIES':
            case 'NMTOKEN':
            case 'NMTOKENS':
            case 'Name':
            case 'NCName':
                return ['type' => 'string', 'description' => 'derived string type: ' . $name];
            default: // undetermined type, return string for now
                \Log::alert('SOAP to Swagger type unknown: ' . print_r($name, true));
                if (!is_string($name)) {
                    $name = 'object or array';
                }

                return ['type' => 'string', 'description' => 'undetermined type: ' . $name];
        }
    }

    /**
     * @param $object
     *
     * @return array
     */
    protected static function object2Array($object)
    {
        if (is_object($object)) {
            return array_map([static::class, __FUNCTION__], get_object_vars($object));
        } elseif (is_array($object)) {
            return array_map([static::class, __FUNCTION__], $object);
        } else {
            return $object;
        }
    }

    protected static function domCheckTypeForEnum($dom, $type)
    {
        $values = [];
        $node = static::domFindType($dom, $type);
        if (!$node) {
            return $values;
        }
        $value_list = $node->getElementsByTagName('enumeration');
        if ($value_list->length == 0) {
            return $values;
        }
        for ($i = 0; $i < $value_list->length; $i++) {
            $values[] = $value_list->item($i)->attributes->getNamedItem('value')->nodeValue;
        }

        return $values;
    }

    /**
     * Look for a type
     *
     * @param \DOMDocument $dom
     * @param string       $class
     *
     * @return \DOMNode
     */
    protected static function domFindType($dom, $class)
    {
        $types_node = $dom->getElementsByTagName('types')->item(0);
        $schema_list = $types_node->getElementsByTagName('schema');
        for ($i = 0; $i < $schema_list->length; $i++) {
            $children = $schema_list->item($i)->getElementsByTagName('simpleType');
            for ($j = 0; $j < $children->length; $j++) {
                $node = $children->item($j);
                if ($node->hasAttributes() &&
                    $node->attributes->getNamedItem('name') &&
                    $node->attributes->getNamedItem('name')->nodeValue == $class
                ) {
                    return $node;
                }
            }
        }

        return null;
    }
}
