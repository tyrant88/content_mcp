<?php

namespace ContentMcp;

use rex;
use rex_addon;
use rex_logger;
use rex_response;
use stdClass;
use Throwable;

/**
 * MCP über Streamable HTTP, ohne Sitzung und ohne Server-Stream:
 * jede Anfrage ist ein POST mit JSON-RPC und bekommt eine JSON-Antwort.
 */
final class Endpoint
{
    private const PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    public function __construct(
        private readonly rex_addon $addon,
    ) {}

    public function handle(): never
    {
        if (!$this->isAuthorized()) {
            rex_response::setHeader('WWW-Authenticate', 'Bearer');
            $this->send(rex_response::HTTP_UNAUTHORIZED, $this->error(null, -32001, 'Unauthorized'));
        }

        if ('POST' !== rex_server('REQUEST_METHOD', 'string', '')) {
            rex_response::setHeader('Allow', 'POST');
            $this->send('405 Method Not Allowed', $this->error(null, -32000, 'Method not allowed'));
        }

        $payload = json_decode(file_get_contents('php://input') ?: '', true);
        if (!is_array($payload)) {
            $this->send(rex_response::HTTP_BAD_REQUEST, $this->error(null, -32700, 'Parse error'));
        }

        if (array_is_list($payload)) {
            $responses = [];
            foreach ($payload as $message) {
                $response = is_array($message) ? $this->handleMessage($message) : $this->error(null, -32600, 'Invalid Request');
                if (null !== $response) {
                    $responses[] = $response;
                }
            }
            $this->send(rex_response::HTTP_OK, [] === $responses ? null : $responses);
        }

        $this->send(rex_response::HTTP_OK, $this->handleMessage($payload));
    }

    private function isAuthorized(): bool
    {
        $header = rex_server('HTTP_AUTHORIZATION', 'string', '') ?: rex_server('REDIRECT_HTTP_AUTHORIZATION', 'string', '');
        if ('' === $header && function_exists('getallheaders')) {
            // Apache reicht den Header je nach Anbindung nicht in $_SERVER durch
            $header = array_change_key_case(getallheaders())['authorization'] ?? '';
        }
        if (!str_starts_with($header, 'Bearer ')) {
            return false;
        }

        $token = Token::authenticate(trim(substr($header, 7)));
        if (null === $token) {
            return false;
        }

        $ip = rex_server('REMOTE_ADDR', 'string', '');
        if (!$token->allowsIp($ip)) {
            (new Tools($this->addon))->log('denied', ['ip' => $ip], $token);

            return false;
        }
        $token->activate(rawurldecode(rex_server('HTTP_X_PYLON_ACTOR', 'string', '')));

        return true;
    }

    /**
     * @param array<mixed> $message
     * @return array<string, mixed>|null null bei Benachrichtigungen (ohne id)
     */
    private function handleMessage(array $message): ?array
    {
        $id = $message['id'] ?? null;
        $method = $message['method'] ?? null;

        if (!is_string($method)) {
            return null === $id ? null : $this->error($id, -32600, 'Invalid Request');
        }
        if (null === $id) {
            return null;
        }

        $params = is_array($message['params'] ?? null) ? $message['params'] : [];

        return match ($method) {
            'initialize' => $this->result($id, $this->initialize($params)),
            'ping' => $this->result($id, new stdClass()),
            'tools/list' => $this->result($id, ['tools' => (new Tools($this->addon))->definitions()]),
            'tools/call' => $this->result($id, $this->callTool($params)),
            default => $this->error($id, -32601, 'Method not found: ' . $method),
        };
    }

    /**
     * @param array<mixed> $params
     * @return array<string, mixed>
     */
    private function initialize(array $params): array
    {
        $requested = $params['protocolVersion'] ?? null;

        return [
            'protocolVersion' => in_array($requested, self::PROTOCOL_VERSIONS, true) ? $requested : self::PROTOCOL_VERSIONS[0],
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => [
                'name' => 'redaxo-' . rex::getServerName(),
                'title' => rex::getServerName(),
                'version' => $this->addon->getVersion(),
            ],
            'instructions' => (new Tools($this->addon))->instructions(),
        ];
    }

    /**
     * @param array<mixed> $params
     * @return array<string, mixed>
     */
    private function callTool(array $params): array
    {
        $name = is_string($params['name'] ?? null) ? $params['name'] : '';
        $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];

        try {
            $data = (new Tools($this->addon))->call($name, $arguments);

            return ['content' => [['type' => 'text', 'text' => $this->encode($data)]]];
        } catch (ToolException $e) {
            return ['content' => [['type' => 'text', 'text' => $e->getMessage()]], 'isError' => true];
        } catch (Throwable $e) {
            rex_logger::logException($e);

            return ['content' => [['type' => 'text', 'text' => 'Interner Fehler: ' . $e->getMessage()]], 'isError' => true];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function result(mixed $id, mixed $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /**
     * @return array<string, mixed>
     */
    private function error(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }

    private function encode(mixed $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function send(string $status, mixed $body): never
    {
        rex_response::cleanOutputBuffers();
        rex_response::setHeader('Cache-Control', 'no-store');

        if (null === $body) {
            rex_response::setStatus('202 Accepted');
            rex_response::sendContent('', 'application/json');
            exit;
        }

        rex_response::setStatus($status);
        rex_response::sendContent($this->encode($body), 'application/json');
        exit;
    }
}
