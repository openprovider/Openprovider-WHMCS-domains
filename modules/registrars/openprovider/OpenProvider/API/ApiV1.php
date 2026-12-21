<?php

namespace OpenProvider\API;

use Openprovider\Api\Rest\Client\Base\ApiException;
use Openprovider\Api\Rest\Client\Base\Configuration;
use GuzzleHttp6\Client as HttpClient;
use Psr\Log\LoggerInterface;
use Symfony\Component\Serializer\NameConverter\CamelCaseToSnakeCaseNameConverter;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

use Carbon\Carbon;
use WHMCS\Database\Capsule;
use GuzzleHttp6\Promise\PromiseInterface;
use GuzzleHttp6\Promise\Create;

class ApiV1 implements ApiInterface
{
    /**
     * @var ApiConfiguration
     */
    private $apiConfiguration;
    /**
     * @var Configuration
     */
    private $configuration;
    /**
     * @var CommandMapping
     */
    private $commandMapping;
    /**
     * @var HttpClient
     */
    private $httpClient;
    /**
     * @var CamelCaseToSnakeCaseNameConverter
     */
    private $camelCaseToSnakeCaseNameConverter;
    /**
     * @var LoggerInterface
     */
    private $logger;
    /**
     * @var ParamsCreator
     */
    private $paramsCreator;
    /**
     * @var Serializer
     */
    private $serializer;
    /**
     * @var \idna_convert
     */
    private $idn;

    /**
     * ApiV1 constructor.
     * @param LoggerInterface $logger
     * @param CamelCaseToSnakeCaseNameConverter $camelCaseToSnakeCaseNameConverter
     */
    public function __construct(
        LoggerInterface $logger,
        CamelCaseToSnakeCaseNameConverter $camelCaseToSnakeCaseNameConverter,
        \idna_convert $idn
    ) {
        $this->camelCaseToSnakeCaseNameConverter = $camelCaseToSnakeCaseNameConverter;
        $this->logger = $logger;
        $this->serializer = new Serializer([new ObjectNormalizer()]);
        $this->idn = $idn;

        $this->apiConfiguration = new ApiConfiguration();
        $this->configuration = new Configuration();
        $this->commandMapping = new CommandMapping();
        $this->paramsCreator = new ParamsCreator();

        $this->httpClient = new HttpClient([
            'headers' => [
                'X-Client' => APIConfig::$moduleVersion . '-' . APIConfig::getInitiator()
            ]
        ]);
    }

    /**
     * @param string $cmd
     * @param array $args
     * @return ResponseInterface
     */
    public function call(string $cmd, array $args = []): ResponseInterface
    {
        $response = new Response();

        try {
            $apiClass = $this->commandMapping->getCommandMapping($cmd, CommandMapping::COMMAND_MAP_CLASS);
            $apiMethod = $this->commandMapping->getCommandMapping($cmd, CommandMapping::COMMAND_MAP_METHOD);
        } catch (\Exception $e) {
            $response = $this->failedResponse($response, $e->getMessage(), $e->getCode());
            $this->log($cmd, $args, $response);

            return $response;
        }

        $service = new $apiClass($this->httpClient, $this->configuration);

        $service->getConfig()->setHost($this->apiConfiguration->getHost());

        if ($this->apiConfiguration->getToken()) {
            $service->getConfig()->setAccessToken($this->apiConfiguration->getToken());
        }

        try {
            $requestParameters = $this->paramsCreator->createParameters($args, $service, $apiMethod);
            $reply = $service->$apiMethod(...$requestParameters);
        } catch (\Exception $e) {
            [$message, $code] = $this->getErrorDetails($e);

            $response = $this->failedResponse($response, $message, $code);
            $this->log($cmd, $args, $response);

            return $response;
        }

        if (isset($reply['warnings'])) {
            $this->addWarning($reply['warnings'], $cmd, $args);
        }

        $data = $this->serializer->normalize($reply->getData());
        $response = $this->successResponse($response, $data);
        $this->log($cmd, $args, $response);

        return $response;
    }

    /**
     * Asynchronous API call
     *
     * @param string $cmd
     * @param array $args
     * @return PromiseInterface
     */
    public function callAsync(string $cmd, array $args = []): PromiseInterface
    {
        $response = new Response();

        try {
            $apiClass  = $this->commandMapping->getCommandMapping($cmd, CommandMapping::COMMAND_MAP_CLASS);
            $apiMethod = $this->commandMapping->getCommandMapping($cmd, CommandMapping::COMMAND_MAP_METHOD);
        } catch (\Exception $e) {
            $response = $this->failedResponse($response, $e->getMessage(), $e->getCode());
            $this->log($cmd, $args, $response);

            // Return a fulfilled promise with failure response (no throwing)
            return Create::promiseFor($response);
        }

        $service = new $apiClass($this->httpClient, $this->configuration);

        $service->getConfig()->setHost($this->apiConfiguration->getHost());
        if ($this->apiConfiguration->getToken()) {
            $service->getConfig()->setAccessToken($this->apiConfiguration->getToken());
        }

        try {
            $requestParameters = $this->paramsCreator->createParameters($args, $service, $apiMethod);
            $promise = $service->$apiMethod(...$requestParameters); // MUST be async method returning PromiseInterface
        } catch (\Exception $e) {
            // Parameter creation or immediate failure
            [$message, $code] = $this->getErrorDetails($e);

            $response = $this->failedResponse($response, $message, $code);
            $this->log($cmd, $args, $response);

            return Create::promiseFor($response);
        }

        // Convert promise result into your ResponseInterface
        return $promise->then(
            function ($reply) use ($cmd, $args, $response) {
                try {
                    // Note: async method returns the SAME model as sync (CustomerGetCustomerResponse, etc.)
                    // Some SDK responses might be arrays; keep as-is with your existing warnings check.
                    if (is_array($reply) && isset($reply['warnings'])) {
                        $this->addWarning($reply['warnings'], $cmd, $args);
                    }

                    // If reply is a model object with getData()
                    if (is_object($reply) && method_exists($reply, 'getData')) {
                        $data = $this->serializer->normalize($reply->getData());
                    } else {
                        // fallback if reply is already data-like (rare, but safe)
                        $data = $this->serializer->normalize($reply);
                    }

                    $success = $this->successResponse($response, is_array($data) ? $data : []);
                    $this->log($cmd, $args, $success);

                    return $success;
                } catch (\Throwable $e) {
                    $fail = $this->failedResponse($response, $e->getMessage(), (int)$e->getCode());
                    $this->log($cmd, $args, $fail);
                    return $fail;
                }
            },
            function ($reason) use ($cmd, $args, $response) {
                // Promise rejected - reason might be ApiException or other Throwable
                $message = $reason instanceof \Throwable ? $reason->getMessage() : 'Async API call failed';
                $code    = $reason instanceof \Throwable ? (int)$reason->getCode() : 0;

                $fail = $this->failedResponse($response, $message, $code);
                $this->log($cmd, $args, $fail);

                // Resolve (not throw) so callers can settle() easily
                return $fail;
            }
        );
    }

    /**
     * @param array $warnings
     * @param string $cmd
     * @param array $args
     */
    private function addWarning($warnings, $cmd, $args)
    {
        $title = "Warning: ";
        $cmd = preg_replace('/(?<!\s)([A-Z])/', ' $1', $cmd); // Insert space before capital letters
        $cmd = ucwords($cmd); // Capitalize words
        $title = "{$title}:{$cmd} Command.";

        if (isset($args['domain'])) {
            $domainName = $args['domain']['name'] ?? null;
            $extension = $args['domain']['extension'] ?? null;
            $fullDomain = $domainName . '.' . $extension;
            $title = "{$title} Domain: {$fullDomain}";
        } else if(isset($args['id'])) {
            $domain = Capsule::table('tbldomains')->where('id', $args['id'])->first();
            if ($domain) {
                $fullDomain = $domain->domain ?? '';
                $title = "{$title} Domain: {$fullDomain}";
            } 
        }

        $description = "";
        $index = 1;
        foreach ($warnings as $warn) {
            if ($warn['code'] != 0 && $warn['code'] != 250) {
                $description .= "Warning {$index}:\nDomain: {$fullDomain}\nCode: {$warn["code"]} \nDescription: {$warn["desc"]} \nData: {$warn["data"]}\n";
                $index++;
            }
        }

        if (!empty($description) && !empty($title)) {
            if ($this->shouldUseModuleQueue($cmd) && isset($args['id'])) {
                $this->addToModuleQueue(
                    'openprovider',
                    'warning',
                    'domain',
                    $args['id'] ?? 0,
                    $description,  
                );
            } else {
                $this->addToDo($title, $description);
            }
        }
    }

    private function shouldUseModuleQueue(string $cmd): bool {
        return in_array($cmd, [
            'restoreDomainRequest',
            'modifyDomainRequest',
        ]);
    }

    private function addToModuleQueue(
        string $module,
        string $moduleAction,
        string $type,
        int $domainid,
        string $error,
    ): void {
    
        Capsule::table('tblmodulequeue')->insert([
            'service_type'       => $type,
            'service_id'         => $domainid,
            'module_name'        => $module,
            'module_action'      => $moduleAction,
            'last_attempt'       => date('Y-m-d H:i:s'),
            'last_attempt_error' => $error,
            'num_retries'        => 0,
            'completed'          => 0,
            'created_at'         => date('Y-m-d H:i:s'),
            'updated_at'         => date('Y-m-d H:i:s'),
        ]);
    }
    
    /**
     * Create New To-do item
     * @param $title
     * @param $description
     */
    private function addToDo($title, $description)
    {
        $today = Carbon::now();
        $todo = [
            'date' => Carbon::now(),
            'title' => $title,
            'description' => $description,
            'admin' => 0,
            'status' => 'Pending',
            'duedate' => $today->addDay()
        ];

        Capsule::table('tbltodolist')->insert($todo);
    }

    /**
     * @return ConfigurationInterface
     */
    public function getConfiguration(): ConfigurationInterface
    {
        return $this->apiConfiguration;
    }

    /**
     * @param array $data
     * @return array
     */
    private function convertReplyKeysToCamelCase(array $data): array
    {
        $result = [];

        foreach ($data as $key => $value) {
            $result[$this->camelCaseToSnakeCaseNameConverter->denormalize($key)] = is_array($value) ?
                $this->convertReplyKeysToCamelCase($value) :
                $value;
        }

        return $result;
    }
  
    /**
     * @param string $cmd
     * @param array $request
     * @param Response $response
     */
    private function log(string $cmd, array $request, Response $response): void
    {
        $logInfo = [
            'request' => $request,
            'response' => [
                'code' => $response->getCode(),
                'message' => $response->getMessage(),
                'total' => $response->getTotal(),
                'data' => $response->getData(),
            ],
        ];


        // Avoid data part of the log to be too big.
        if ($response->getTotal() > 1000) {
            $logInfo = [
                'request' => $request,
                'response' => [
                    'code' => $response->getCode(),
                    'message' => "data is not displayed in the log due to the total being greater than 1000.",
                    'total' => $response->getTotal(),
                    'data' => "",
                ],
            ];
         }
        

        // Check if Message contains "Invalid country code" phrases
        if (
            strpos($response->getMessage(), "Invalid country code") !== false
        ) {
             $logInfo = [
                'request' => $request,
                'response' => [
                  'message' => "Invalid country code! List of supported country codes: https://support.openprovider.eu/hc/en-us/articles/13344317042450-Supported-country-codes-for-registration",
                  'total' => $response->getTotal(),
                  'data' => $response->getData(),
              ],
            ];          
        }

        $this->logger->info($cmd, $logInfo);
    }

    /**
     * @param ResponseInterface $response
     * @param string $message
     * @param int $code
     * @return ResponseInterface
     */
    /**
     * Get error message and code from an API exception
     *
     * @param \Exception $e
     * @return array [message, code]
     */
    private function getErrorDetails(\Exception $e): array
    {
        // Prefer the full response body, the message only has a truncated summary
        $body = $e instanceof ApiException ? $e->getResponseBody() : null;
        $responseData = is_string($body) || (is_object($body) && method_exists($body, '__toString'))
            ? json_decode((string) $body, true)
            : $this->serializer->normalize($body);

        if (!is_array($responseData)) {
            $responseData = $this->serializer->normalize(
                json_decode(substr($e->getMessage(), strpos($e->getMessage(), 'response:') + strlen('response:')))
            );
        }

        $message = $responseData['desc'] ?? $e->getMessage();
        $code = $responseData['code'] ?? $e->getCode();

        // Code 399 keeps the actual reason in data
        if ($code == 399 && isset($responseData['data']) && is_scalar($responseData['data']) && $responseData['data'] !== '') {
            $message .= '. ' . $responseData['data'];
        }

        return [(string) $message, (int) $code];
    }

    private function failedResponse(ResponseInterface $response, string $message, int $code): ResponseInterface
    {
        $response->setMessage($message);
        $response->setCode($code);

        return $response;
    }

    /**
     * @param ResponseInterface $response
     * @param array $data
     * @return ResponseInterface
     */
    private function successResponse(ResponseInterface $response, array $data): ResponseInterface
    {
        $data = $this->convertReplyKeysToCamelCase($data);

        $response->setTotal($data['total'] ?? 0);
        unset($data['total']);

        $response->setCode($data['code'] ?? 0);
        unset($data['code']);

        $response->setData($data);

        return $response;
    }

    /**
     * @param string $domainName
     * @return string
     */
    private function idnaConvertDomainName(string $domainName): string
    {
        $convertedDomainName = $domainName;
        if (!preg_match('//u', $convertedDomainName)) {
            $convertedDomainName = utf8_encode($convertedDomainName);
        }

        return $this->idn->encode($convertedDomainName);
    }
}
