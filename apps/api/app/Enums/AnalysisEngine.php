<?php

namespace App\Enums;

enum AnalysisEngine: string
{
    case Local = 'local';
    case OpenRouter = 'openrouter';
    case Anthropic = 'anthropic';

    /** What an operator reads on a chart legend. */
    public function label(): string
    {
        return match ($this) {
            self::Local => 'Local (Ollama)',
            self::OpenRouter => 'OpenRouter',
            self::Anthropic => 'Claude',
        };
    }

    /**
     * A chart colour pair per engine: the free local engine green, each paid
     * one its own warm hue so historic OpenRouter spend and Claude spend stay
     * distinguishable on the same chart.
     *
     * @return array{border: string, background: string}
     */
    public function colors(): array
    {
        return match ($this) {
            self::Local => ['border' => '#377245', 'background' => '#E2EFE3'],
            self::OpenRouter => ['border' => '#8A5A00', 'background' => '#F6EBD3'],
            self::Anthropic => ['border' => '#B2391F', 'background' => '#F9E3DB'],
        };
    }
}
