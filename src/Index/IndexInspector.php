<?php

namespace ManticoreSync\Index;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use InvalidArgumentException;

class IndexInspector
{
    /**
     * @var array<string, IndexSchema>
     */
    protected array $schemas = [];

    protected ?bool $buddy = null;

    /**
     * @param  ConnectionResolverInterface  $resolver
     */
    public function __construct(protected ConnectionResolverInterface $resolver)
    {
    }

    /**
     * Describe an index, cached for the life of the process.
     *
     * @param  string  $index
     * @return IndexSchema
     */
    public function schema(string $index): IndexSchema
    {
        if (isset($this->schemas[$index])) {
            return $this->schemas[$index];
        }

        $this->assertIdentifier($index);

        $connection = $this->connection();

        $desc   = $connection->select('DESC ' . $index);
        $create = (array) ($connection->select('SHOW CREATE TABLE ' . $index)[0] ?? []);

        return $this->schemas[$index] = new IndexSchema($desc, (string) ($create['Create Table'] ?? ''));
    }

    /**
     * Drop the cached schema of one index, or of all of them.
     *
     * @param  string|null  $index
     * @return void
     */
    public function forget(?string $index = null): void
    {
        if ($index === null) {
            $this->schemas = [];

            return;
        }

        unset($this->schemas[$index]);
    }

    /**
     * Whether SHOW VERSION lists Manticore Buddy, which partial REPLACE needs.
     *
     * @return bool
     */
    public function buddyAvailable(): bool
    {
        if ($this->buddy !== null) {
            return $this->buddy;
        }

        $found = false;

        foreach ($this->connection()->select('SHOW VERSION') as $row) {
            if (strcasecmp((string) (((array) $row)['Component'] ?? ''), 'Buddy') === 0) {
                $found = true;
                break;
            }
        }

        $this->buddy = $found;

        return $this->buddy;
    }

    /**
     * Remember that partial REPLACE failed, so it is not attempted again.
     *
     * @return void
     */
    public function markBuddyUnavailable(): void
    {
        $this->buddy = false;
    }

    /**
     * @return ConnectionInterface
     */
    protected function connection(): ConnectionInterface
    {
        return $this->resolver->connection((string) config('manticore-eloquent.connection', 'manticore'));
    }

    /**
     * @param  string  $index
     * @return void
     */
    protected function assertIdentifier(string $index): void
    {
        if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $index)) {
            throw new InvalidArgumentException("Invalid Manticore index name [{$index}].");
        }
    }
}
