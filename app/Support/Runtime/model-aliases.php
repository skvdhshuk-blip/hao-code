<?php

declare(strict_types=1);

// Keep existing custom providers, type declarations and catch clauses working.
// PHP does not autoload a class referenced only by catch or instanceof.
class_alias(HaoAi\Provider\LlmProvider::class, HaoCode\Services\Api\LlmProvider::class);
class_alias(HaoAi\Provider\ApiKeyAwareProvider::class, HaoCode\Services\Api\ApiKeyAwareProvider::class);
class_alias(HaoAi\Provider\StreamEvent::class, HaoCode\Services\Api\StreamEvent::class);
class_alias(HaoAi\Provider\ApiErrorException::class, HaoCode\Services\Api\ApiErrorException::class);
class_alias(HaoAi\Provider\ProviderRegistry::class, HaoCode\Services\Api\ProviderRegistry::class);
class_alias(HaoAi\Provider\ProviderMessageAdapter::class, HaoCode\Services\Api\ProviderMessageAdapter::class);
class_alias(HaoAi\Provider\EndpointRedactor::class, HaoCode\Services\Api\EndpointRedactor::class);
class_alias(HaoAi\Provider\RequestHeaders::class, HaoCode\Services\Api\RequestHeaders::class);
class_alias(HaoAi\Provider\RetryDelay::class, HaoCode\Services\Api\RetryDelay::class);
class_alias(HaoAi\Capability\CapabilityStatus::class, HaoCode\Services\Api\Capability\CapabilityStatus::class);
class_alias(HaoAi\Capability\ProviderCapabilityProfile::class, HaoCode\Services\Api\Capability\ProviderCapabilityProfile::class);
class_alias(HaoAi\Capability\ProviderCapabilityRegistry::class, HaoCode\Services\Api\Capability\ProviderCapabilityRegistry::class);
class_alias(HaoAi\Capability\ResolvedProviderCapabilities::class, HaoCode\Services\Api\Capability\ResolvedProviderCapabilities::class);
class_alias(HaoAi\Model\ModelCatalog::class, HaoCode\Services\Settings\ModelCatalog::class);
class_alias(HaoAi\Model\ProviderType::class, HaoCode\Services\Settings\ProviderType::class);
class_alias(HaoAi\Model\ModelLimitResolver::class, HaoCode\Services\Settings\ModelLimitResolver::class);
class_alias(HaoAi\Model\ModelCapabilities::class, HaoCode\Services\Settings\ModelCapabilities::class);
class_alias(HaoAi\Model\ResolvedProviderConfig::class, HaoCode\Services\Settings\ResolvedProviderConfig::class);
class_alias(HaoAi\Http\BoundedResponseBodyReader::class, HaoCode\Support\Http\BoundedResponseBodyReader::class);
class_alias(HaoAi\Http\BoundedSseLineBuffer::class, HaoCode\Support\Streaming\BoundedSseLineBuffer::class);
class_alias(HaoAi\ToolCall::class, HaoCode\Services\Agent\ToolCall::class);
