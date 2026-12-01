<?php

namespace App\Services\AI;

use InvalidArgumentException;

/**
 * The fixed instructions of the AI proposals, kept as versioned text files
 * («instruction sets») under resources/ai/instructions/{set}/ instead of in
 * code, so a new wording can be reviewed and measured before it is used.
 *
 * The app always uses the `current` set: the set is never read from env or
 * config. Only the evaluation command (app:ai-eval) switches sets, through
 * use(). Registered as a singleton so that command and the job share it.
 *
 * Files hold plain text with `{{key}}` placeholders; leading and trailing
 * blank lines of a file are ignored, so editors that add or drop a final
 * newline do not change the prompt.
 */
class AiInstructions
{
    public const SET_CURRENT = 'current';

    public const SET_CANDIDATE = 'candidate';

    private string $basePath;

    private string $set = self::SET_CURRENT;

    public function __construct(?string $basePath = null)
    {
        $this->basePath = rtrim($basePath ?? resource_path('ai/instructions'), '/');
    }

    /** Switches to another set; fails loudly when it does not exist. */
    public function use(string $set): void
    {
        if (preg_match('/^[a-z0-9_-]+$/', $set) !== 1 || ! is_dir($this->basePath.'/'.$set)) {
            throw new InvalidArgumentException("Unknown instruction set [{$set}].");
        }

        $this->set = $set;
    }

    public function set(): string
    {
        return $this->set;
    }

    /**
     * The file {set}/{name}.txt with every `{{key}}` replaced by $vars[key].
     *
     * @param  array<string, string>  $vars
     */
    public function text(string $name, array $vars = []): string
    {
        $path = $this->directory().'/'.$name.'.txt';

        if (preg_match('/^[a-z0-9_]+$/', $name) !== 1 || ! is_file($path)) {
            throw new InvalidArgumentException("Missing instruction file [{$this->set}/{$name}.txt].");
        }

        $template = trim((string) file_get_contents($path), "\n");

        preg_match_all('/\{\{(\w+)\}\}/', $template, $matches);
        $missing = array_diff(array_unique($matches[1]), array_keys($vars));

        if ($missing !== []) {
            throw new InvalidArgumentException(
                "Unfilled placeholder(s) in [{$this->set}/{$name}.txt]: ".implode(', ', $missing).'.'
            );
        }

        $replacements = [];
        foreach ($vars as $key => $value) {
            $replacements['{{'.$key.'}}'] = $value;
        }

        // One pass: a value that happens to contain "{{x}}" is never re-filled.
        return strtr($template, $replacements);
    }

    /**
     * First 12 hex chars of a sha256 over the set's files, sorted by name,
     * each as "name\n" + content: any change to any file gives a new version.
     */
    public function version(): string
    {
        $files = glob($this->directory().'/*.txt') ?: [];
        sort($files);

        $hash = hash_init('sha256');
        foreach ($files as $file) {
            hash_update($hash, basename($file)."\n".file_get_contents($file));
        }

        return substr(hash_final($hash), 0, 12);
    }

    private function directory(): string
    {
        return $this->basePath.'/'.$this->set;
    }
}
