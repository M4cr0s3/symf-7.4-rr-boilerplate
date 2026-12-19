<?php

declare(strict_types=1);

namespace App\Http\Request;

use App\Http\Exception\ApiProblemException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Serializer\SerializerInterface;

final readonly class RequestBodyReader
{
    public function __construct(private SerializerInterface $serializer)
    {
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    public function read(Request $request, string $class): object
    {
        $contentType = (string) $request->headers->get('Content-Type', '');
        if (1 !== preg_match('#^application/(?:[\w.+-]+\+)?json(?:\s*;|$)#i', $contentType)) {
            throw new ApiProblemException(415, 'UNSUPPORTED_MEDIA_TYPE', 'Content-Type must be application/json.');
        }

        $content = $request->getContent();
        try {
            $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ApiProblemException(400, 'INVALID_JSON', 'Request body must be valid JSON.');
        }
        if (!\is_array($decoded) || array_is_list($decoded)) {
            throw new ApiProblemException(400, 'INVALID_REQUEST', 'Request body must be a JSON object.');
        }

        try {
            $object = $this->serializer->deserialize($content, $class, 'json');
        } catch (\Throwable) {
            throw new ApiProblemException(400, 'INVALID_REQUEST', 'Request body does not match the expected JSON shape.');
        }
        if (!$object instanceof $class) {
            throw new ApiProblemException(400, 'INVALID_REQUEST', 'Request body does not match the expected JSON shape.');
        }

        return $object;
    }
}
