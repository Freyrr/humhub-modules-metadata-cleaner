<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace metadataCleaner;

use Yii;
use yii\log\Logger;

/**
 * Collects the errors logged while a test runs.
 *
 * The module catches database and other errors so that uploads keep
 * working, and only logs them (category "metadata-cleaner"). A query broken
 * by a schema change of a new HumHub version is then silent for the code
 * under test: the tests check this log instead.
 */
final class ModuleErrorLog extends Logger
{
    /** @var string[] */
    public array $errors = [];

    private ?Logger $previous = null;

    public static function start(): self
    {
        $logger = new self();
        $logger->previous = Yii::getLogger();
        $logger->dispatcher = $logger->previous->dispatcher;
        Yii::setLogger($logger);

        return $logger;
    }

    /**
     * Stops collecting and returns the errors logged since start().
     *
     * @return string[]
     */
    public function stop(): array
    {
        if ($this->previous !== null) {
            Yii::setLogger($this->previous);
            $this->previous = null;
        }

        return $this->errors;
    }

    public function log($message, $level, $category = 'application')
    {
        if ($level === self::LEVEL_ERROR && (str_starts_with($category, 'metadata-cleaner') || str_starts_with($category, 'yii\db'))) {
            if ($message instanceof \Throwable) {
                $message = get_class($message) . ': ' . $message->getMessage() . ' (' . $message->getFile() . ':' . $message->getLine() . ')';
            } elseif (!is_string($message)) {
                $message = var_export($message, true);
            }
            $this->errors[] = "[$category] $message";
        }
        if ($this->previous !== null) {
            $this->previous->log($message, $level, $category);
        }
    }
}
