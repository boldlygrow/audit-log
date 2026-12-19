<?php

use BoldlyGrow\AuditLog\AuditLog;
use BoldlyGrow\AuditLog\Models\AuditLog as AuditLogModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Mockery\Exception\InvalidCountException;

/**
 * Whether the system log received the entry for this message.
 */
function loggedAfterCommit(string $message): bool
{
    try {
        Log::shouldHaveReceived('log')->withArgs(fn ($level, $logged) => str_ends_with($logged, ' ' . $message));
    } catch (InvalidCountException) {
        return false;
    }

    return true;
}

/**
 * Create an audit event that is logged and persisted.
 */
function auditAfterCommit(string $message): void
{
    AuditLog::create(...auditArgs([
        'event_type' => 'test.record.' . strtolower($message) . '.success',
        'message' => $message,
        'log' => true,
        'database' => true,
    ]));
}

beforeEach(function () {
    Log::spy();
});

it('writes the entry immediately inside a transaction by default', function () {
    try {
        DB::transaction(function () {
            auditAfterCommit('Default');

            expect(loggedAfterCommit('Default'))->toBeTrue();

            throw new RuntimeException('Refused');
        });
    } catch (RuntimeException) {
        // The transaction was rolled back.
    }

    expect(loggedAfterCommit('Default'))->toBeTrue()
        ->and(AuditLogModel::where('message', 'Default')->count())->toBe(0);
});

it('writes the entry immediately inside a transaction when a published config has no after_commit key', function () {
    config()->set('audit-log.log', []);

    DB::transaction(function () {
        auditAfterCommit('Unset');

        expect(loggedAfterCommit('Unset'))->toBeTrue();
    });
});

describe('system log entry after commit', function () {
    beforeEach(function () {
        config()->set('audit-log.log.after_commit', true);
    });

    it('writes the entry immediately outside a transaction', function () {
        auditAfterCommit('Outside');

        expect(loggedAfterCommit('Outside'))->toBeTrue()
            ->and(AuditLogModel::where('message', 'Outside')->count())->toBe(1);
    });

    it('writes the entry when the transaction commits, and not before', function () {
        DB::transaction(function () {
            auditAfterCommit('Committed');

            expect(loggedAfterCommit('Committed'))->toBeFalse();
        });

        expect(loggedAfterCommit('Committed'))->toBeTrue()
            ->and(AuditLogModel::where('message', 'Committed')->count())->toBe(1);
    });

    it('drops the entry and the row when the transaction rolls back', function () {
        try {
            DB::transaction(function () {
                auditAfterCommit('RolledBack');

                throw new RuntimeException('Refused');
            });
        } catch (RuntimeException) {
            // The transaction was rolled back.
        }

        expect(loggedAfterCommit('RolledBack'))->toBeFalse()
            ->and(AuditLogModel::where('message', 'RolledBack')->count())->toBe(0);
    });

    it('drops only the entries of a savepoint that rolls back', function () {
        DB::transaction(function () {
            auditAfterCommit('Outer');

            try {
                DB::transaction(function () {
                    auditAfterCommit('Inner');

                    throw new RuntimeException('Refused');
                });
            } catch (RuntimeException) {
                // Only the savepoint was rolled back.
            }
        });

        expect(loggedAfterCommit('Outer'))->toBeTrue()
            ->and(loggedAfterCommit('Inner'))->toBeFalse()
            ->and(AuditLogModel::where('message', 'Outer')->count())->toBe(1)
            ->and(AuditLogModel::where('message', 'Inner')->count())->toBe(0);
    });

    it('waits for the commit when the event is only logged', function () {
        DB::transaction(function () {
            AuditLog::create(...auditArgs(['message' => 'LogOnly', 'log' => true]));

            expect(loggedAfterCommit('LogOnly'))->toBeFalse();
        });

        expect(loggedAfterCommit('LogOnly'))->toBeTrue();
    });

    it('waits for the transaction on the audit log model\'s connection', function () {
        config()->set('database.connections.audit', config('database.connections.testing'));
        config()->set('audit-log.database.model', AuditLogOnOtherConnection::class);

        // A transaction on the default connection is not the audit log's.
        DB::transaction(function () {
            AuditLog::create(...auditArgs(['message' => 'DefaultConnection', 'log' => true]));

            expect(loggedAfterCommit('DefaultConnection'))->toBeTrue();
        });

        DB::connection('audit')->transaction(function () {
            AuditLog::create(...auditArgs(['message' => 'AuditConnection', 'log' => true]));

            expect(loggedAfterCommit('AuditConnection'))->toBeFalse();
        });

        expect(loggedAfterCommit('AuditConnection'))->toBeTrue();
    });

    it('writes the entry immediately inside a transaction when after_commit is false', function () {
        config()->set('audit-log.log.after_commit', false);

        try {
            DB::transaction(function () {
                auditAfterCommit('Immediate');

                expect(loggedAfterCommit('Immediate'))->toBeTrue();

                throw new RuntimeException('Refused');
            });
        } catch (RuntimeException) {
            // The transaction was rolled back.
        }

        expect(loggedAfterCommit('Immediate'))->toBeTrue()
            ->and(AuditLogModel::where('message', 'Immediate')->count())->toBe(0);
    });

    it('writes the package\'s own warnings immediately inside a transaction', function () {
        config()->set('audit-log.database.table', 'missing_audit_table');

        DB::transaction(function () {
            AuditLog::create(...auditArgs(['database' => true]));

            Log::shouldHaveReceived('log')->withArgs(
                fn ($level, $message) => $level === 'warning' && str_contains($message, 'Audit Logs database table not found')
            );
        });
    });
});

/**
 * The shipped model on a connection of its own.
 */
class AuditLogOnOtherConnection extends AuditLogModel
{
    protected $connection = 'audit';
}
