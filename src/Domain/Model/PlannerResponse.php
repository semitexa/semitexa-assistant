<?php

declare(strict_types=1);

namespace Semitexa\Assistant\Domain\Model;

use Semitexa\Assistant\Domain\Enum\PlannerResponseType;

final readonly class PlannerResponse
{
    /**
     * @param PlannerResponseType $type
     * @param string|null $skill Skill name for propose_skill
     * @param array<string, mixed> $arguments Arguments for proposed skill
     * @param string $reason Explanation from the model
     * @param float|null $confidence 0.0-1.0 confidence score
     * @param string|null $message Text content for answer/ask/refuse types
     */
    public function __construct(
        public PlannerResponseType $type,
        public ?string $skill = null,
        public array $arguments = [],
        public string $reason = '',
        public ?float $confidence = null,
        public ?string $message = null,
        public bool $jsonExtractionFailed = false,
        /**
         * Ordered skill chain for propose_pipeline (orchestration).
         *
         * @var list<array{skill: string, arguments: array<string, mixed>}>
         */
        public array $steps = [],
        /**
         * What was asked about the things kept here that nothing read for this message says, as the model named it;
         * null when nothing is missing. An answer may say of it only that it is not known. A model that takes no tools
         * does not name it.
         */
        public ?string $notRead = null,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $data = ['type' => $this->type->value];

        if ($this->skill !== null) {
            $data['skill'] = $this->skill;
        }

        if ($this->arguments) {
            $data['arguments'] = $this->arguments;
        }

        if ($this->reason !== '') {
            $data['reason'] = $this->reason;
        }

        if ($this->confidence !== null) {
            $data['confidence'] = $this->confidence;
        }

        if ($this->message !== null) {
            $data['message'] = $this->message;
        }

        if ($this->jsonExtractionFailed) {
            $data['json_extraction_failed'] = true;
        }

        if ($this->steps !== []) {
            $data['steps'] = $this->steps;
        }

        if ($this->notRead !== null) {
            $data['not_read'] = $this->notRead;
        }

        return $data;
    }
}
