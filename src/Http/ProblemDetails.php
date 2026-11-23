<?php

declare(strict_types=1);

namespace PhrameCms\Routing\Http;

final readonly class ProblemDetails
{
    private const array RESERVED_MEMBERS = ['type', 'title', 'status', 'detail', 'instance'];

    /**
     * @param array<string, mixed> $extensions
     */
    public function __construct(
        public string $type,
        public string $title,
        public int $status,
        public ?string $detail = null,
        public ?string $instance = null,
        public array $extensions = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'type' => $this->type,
            'title' => $this->title,
            'status' => $this->status,
        ];

        if ($this->detail !== null) {
            $data['detail'] = $this->detail;
        }

        if ($this->instance !== null) {
            $data['instance'] = $this->instance;
        }

        foreach ($this->extensions as $key => $value) {
            if (in_array($key, self::RESERVED_MEMBERS, true)) {
                continue;
            }

            $data[$key] = $value;
        }

        return $data;
    }
}
