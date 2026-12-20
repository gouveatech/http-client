<?php
declare(strict_types=1);

namespace GouveaTech\HttpClient;

use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

final class NetworkException extends RuntimeException implements NetworkExceptionInterface
{
    public function __construct(private readonly RequestInterface $request)
    {
        parent::__construct('The HTTP request could not be completed because of a network or protocol failure.');
    }

    public function getRequest(): RequestInterface
    {
        return $this->request;
    }
}
