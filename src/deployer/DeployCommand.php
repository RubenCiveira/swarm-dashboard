<?php

/**
 * A build step that failed. It carries the log written up to the failure (command output included),
 * so the saved deployment log shows why it failed and not only the message.
 */
class DeployStepException extends \RuntimeException
{
    public function __construct(string $message, private readonly string $stepLog = '')
    {
        parent::__construct($message);
    }

    public function getStepLog(): string
    {
        return $this->stepLog;
    }
}

/**
 * Runs a command, appends its output (stdout and stderr) to $log and throws DeployStepException
 * if it does not end with code 0. Returns the output.
 */
function deployRun(string $cmd, string &$log): string
{
    $output = [];
    $code = 0;
    exec("{$cmd} 2>&1", $output, $code);
    $text = $output ? implode("\n", $output) . "\n" : '';
    $log .= $text;
    if ($code === 127) {
        throw new DeployStepException("Comando no encontrado (código 127) con PATH=" . getenv('PATH') . ": {$cmd}", $log);
    }
    if ($code !== 0) {
        throw new DeployStepException("El comando terminó con código {$code}: {$cmd}", $log);
    }
    return $text;
}
