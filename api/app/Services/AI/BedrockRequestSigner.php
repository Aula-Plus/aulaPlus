<?php

namespace App\Services\AI;

use Aws\Credentials\CredentialsInterface;
use Aws\Signature\SignatureV4;
use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;

/**
 * Signs Bedrock Runtime requests with AWS Signature V4 using the environment's
 * credentials (the ECS task role in production), so no Bedrock key is stored
 * anywhere. The credential provider is the AWS SDK's; memoized, it refreshes
 * the role's temporary credentials before they expire. Credentials are never
 * logged nor kept beyond the signature.
 */
final class BedrockRequestSigner
{
    /** Bedrock Runtime's SigV4 signing name. */
    private const SERVICE = 'bedrock';

    /**
     * @param  Closure(): PromiseInterface  $credentials  an AWS SDK credential provider
     */
    public function __construct(private readonly Closure $credentials) {}

    public function sign(RequestInterface $request, string $region): RequestInterface
    {
        /** @var CredentialsInterface $credentials */
        $credentials = ($this->credentials)()->wait();

        return (new SignatureV4(self::SERVICE, $region))->signRequest($request, $credentials);
    }
}
