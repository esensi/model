<?php

use Esensi\Model\Contracts\HashingModelInterface;
use Esensi\Model\Traits\HashingModelTrait;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Hashing\BcryptHasher;
use PHPUnit\Framework\TestCase;

class RehashAttributesTest extends TestCase
{
    private RehashRecord $record;

    /** Seed two low-cost hashes in an isolated SQLite database. */
    protected function setUp(): void
    {
        parent::setUp();
        $db = new Manager();
        $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $db->setEventDispatcher(new Dispatcher());
        $db->bootEloquent();
        $db->getConnection()->getSchemaBuilder()->create('records', function ($table) {
            $table->id();
            $table->string('pin');
            $table->string('secret');
            $table->string('unused')->nullable();
            $table->string('label')->nullable();
        });

        $hasher = new BcryptHasher(['rounds' => 5]);
        RehashRecord::query()->insert([
            'pin' => $hasher->make('0', ['rounds' => 4]),
            'secret' => $hasher->make('example', ['rounds' => 4]),
        ]);
        $this->record = RehashRecord::findOrFail(1);
        $this->record->setHasher($hasher);
    }

    /** Clear Eloquent's shared model and connection state between tests. */
    protected function tearDown(): void
    {
        Model::clearBootedModels();
        Model::unsetEventDispatcher();
        Model::unsetConnectionResolver();
        parent::tearDown();
    }

    /** Both fields must be hashed before the first saving listener runs. */
    public function testMultipleFieldsUseOneSaveAndExposeOnlyHashesToObservers(): void
    {
        $record = $this->record;
        $saves = 0;
        RehashRecord::saving(function ($model) use (&$saves) {
            ++$saves;
            $this->assertTrue($model->checkHash('0', $model->pin));
            $this->assertTrue($model->checkHash('example', $model->secret));
        });

        $this->assertTrue($record->needsRehash($record->pin));
        $this->assertTrue($record->canRehash('pin', '0'));
        $this->assertTrue($record->rehashAttributes(['pin' => '0', 'secret' => 'example']));
        $this->assertSame(1, $saves);
        $saved = $record->fresh();
        $this->assertFalse($record->needsRehash($saved->pin));
        $this->assertFalse($record->needsRehash($saved->secret));
        $this->assertTrue($record->checkHash('0', $saved->pin));
        $this->assertTrue($record->checkHash('example', $saved->secret));
        $this->assertSame(['pin', 'secret', 'unused'], $record->getHashable());
        $this->assertFalse($record->rehashAttributes(['pin' => '0']));
        $this->assertSame(1, $saves);
    }

    /** Check the selected hasher's settings and reject invalid hash inputs. */
    public function testNeedsRehashUsesTheSelectedHasher(): void
    {
        $record = $this->record;
        $matchingHasher = new BcryptHasher(['rounds' => 4]);
        $this->assertTrue($record->needsRehash($record->pin));
        $this->assertFalse($record->needsRehash($record->pin, $matchingHasher));

        foreach ([null, false, 0, '', []] as $invalid) {
            $this->assertFalse($record->needsRehash($invalid));
        }
    }

    /** Forcing a cost upgrade must still verify each field independently. */
    public function testForceStillRequiresTheMatchingPlaintextForEachField(): void
    {
        $record = $this->record;
        $old = $record->secret;
        $this->assertTrue($record->rehashAttributes(['pin' => '0', 'secret' => 'wrong'], true));
        $this->assertSame($old, $record->fresh()->secret);
        $pin = $record->pin;
        $this->assertFalse($record->rehashAttributes(['pin' => $pin], true));
        $this->assertTrue($record->rehashAttributes(['pin' => '0'], true));
        $this->assertNotSame($pin, $record->fresh()->pin);
    }

    /** Invalid input and disabled hashing must never trigger a save. */
    public function testInvalidValuesAndDisabledHashingDoNotSave(): void
    {
        $record = $this->record;
        RehashRecord::saving(function () {
            $this->fail('No fields were eligible for rehashing.');
        });
        foreach ([null, false, 0, [], '', 'wrong'] as $value) {
            $this->assertFalse($record->canRehash('pin', $value, true));
        }
        $this->assertFalse($record->rehashAttributes([]));
        $this->assertFalse($record->rehashAttributes(['0', 'unused' => 'abc', 'label' => 'abc', 'missing' => 'abc'], true));
        $record->setHashing(false);
        $this->assertFalse($record->rehashAttributes(['pin' => '0'], true));
        $this->assertFalse($record->getHashing());
    }

    /** A rehash must not persist unrelated edits or replace a pending secret. */
    public function testPendingEditsAreNotOverwrittenOrSaved(): void
    {
        $record = $this->record;
        $record->secret = 'new secret';
        $this->assertFalse($record->canRehash('secret', 'example', true));
        $this->assertFalse($record->rehashAttributes(['pin' => '0', 'secret' => 'example']));
        $this->assertSame('new secret', $record->secret);
        $this->assertTrue($record->needsRehash($record->fresh()->pin));
    }

    /** Verified batches skip current hashes unless the caller requests rotation. */
    public function testVerifiedRehashAppliesTheCostCheckPerField(): void
    {
        $record = $this->record;
        $this->assertTrue($record->rehashVerifiedAttributes(['pin' => '0']));
        $pin = $record->pin;
        $values = ['pin' => '0', 'secret' => 'example'];

        $this->assertTrue($record->rehashVerifiedAttributes($values));
        $saved = $record->fresh();
        $this->assertSame($pin, $saved->pin);
        $this->assertFalse($record->needsRehash($saved->secret));
        $this->assertFalse($record->rehashVerifiedAttributes($values));

        $this->assertTrue($record->rehashVerifiedAttributes($values, force: true));
        $saved = $record->fresh();
        $this->assertNotSame($pin, $saved->pin);
        $this->assertTrue($record->checkHash('0', $saved->pin));
    }

    /** Even trusted callers may only upgrade fields configured for hashing. */
    public function testVerifiedRehashSkipsUnconfiguredFields(): void
    {
        $record = $this->record;
        $this->assertFalse($record->rehashVerifiedAttributes(['label' => 'example']));
        $this->assertTrue($record->rehashVerifiedAttributes(['label' => 'example', 'pin' => '0']));
        $saved = $record->fresh();
        $this->assertNull($saved->label);
        $this->assertFalse($record->needsRehash($saved->pin));
        $this->assertTrue($record->checkHash('0', $saved->pin));
    }

    /** Reassigning the generated value during a save must not hash it twice. */
    public function testSavingObserverCanReassignTheGeneratedHash(): void
    {
        $record = $this->record;
        RehashRecord::saving(function ($model) {
            $model->secret = $model->secret;
        });

        $this->assertTrue($record->rehashAttributes(['secret' => 'example']));
        $this->assertTrue($record->checkHash('example', $record->fresh()->secret));
    }

    /** A single zero is valid plaintext, including when a listener supplies it. */
    public function testStringZeroIsHashedOnAssignmentAndObserverReplacement(): void
    {
        $record = $this->record;
        $record->unused = '0';
        $this->assertTrue($record->save());
        $this->assertTrue($record->checkHash('0', $record->fresh()->unused));

        RehashRecord::saving(function ($model) {
            $model->secret = '0';
        });
        $this->assertTrue($record->rehashAttributes(['secret' => 'example']));
        $this->assertTrue($record->checkHash('0', $record->fresh()->secret));
    }

    /** Other empty values retain their original types before database conversion. */
    public function testOtherEmptyValuesRemainUnhashed(): void
    {
        foreach ([null, '', false, 0, 0.0, []] as $value) {
            $this->record->setHashingAttribute('unused', $value);
            $this->assertSame($value, $this->record->unused);
        }
    }

    /** An observer's replacement needs hashing while the other field stays intact. */
    public function testSavingObserverCanReplaceOneOfTheRehashedFields(): void
    {
        $record = $this->record;
        RehashRecord::saving(function ($model) {
            $this->assertTrue($model->isHashable('secret'));
            $model->secret = 'replacement';
        });

        $this->assertTrue($record->rehashAttributes(['pin' => '0', 'secret' => 'example']));
        $saved = $record->fresh();
        $this->assertTrue($record->checkHash('replacement', $saved->secret));
        $this->assertTrue($record->checkHash('0', $saved->pin));
    }

    /** An unrelated legacy value must survive a partial upgrade unchanged. */
    public function testUnverifiedStoredValuesRemainUntouched(): void
    {
        RehashRecord::query()->update(['unused' => 'legacy-value']);
        $record = $this->record->refresh();
        $this->assertFalse($record->canRehash('unused', 'legacy-value', true));
        $this->assertTrue($record->rehashAttributes(['pin' => '0', 'unused' => 'wrong']));
        $this->assertSame('legacy-value', $record->fresh()->unused);
    }

    /** A saved listener can throw after both hashes reach the database. */
    public function testExceptionAfterWritingBothHashesKeepsThemClean(): void
    {
        $record = $this->record;
        RehashRecord::saved(function () {
            throw new RuntimeException('after write');
        });
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('after write');
        try {
            $record->rehashAttributes(['pin' => '0', 'secret' => 'example']);
        } finally {
            $this->assertFalse($record->isDirty());
            $this->assertSame($record->fresh()->getAttributes(), $record->getAttributes());
            $this->assertFalse($record->needsRehash($record->pin));
            $this->assertFalse($record->needsRehash($record->secret));
        }
    }

    /** Retrying must preserve a hash generated for a field added by a listener. */
    public function testRetryAfterLaterSavedListenerDoesNotRehashAnotherFieldTwice(): void
    {
        $record = $this->record;
        RehashRecord::saving(function ($model) {
            if ($model->unused === null) {
                $model->unused = 'new value';
            }
        });
        RehashRecord::saved(function () {
            static $first = true;
            if ($first) {
                $first = false;
                throw new RuntimeException('after write');
            }
        });

        try {
            $record->rehashAttributes(['pin' => '0']);
            $this->fail('Expected the saved listener to throw.');
        } catch (RuntimeException $exception) {
            $this->assertSame('after write', $exception->getMessage());
        }

        $this->assertTrue($record->save());
        $this->assertTrue($record->checkHash('new value', $record->fresh()->unused));
    }

    /** A late replacement must cancel the whole batch before plaintext reaches SQL. */
    public function testLateReplacementCancelsRehash(): void
    {
        $record = $this->record;
        $original = $record->getAttributes();
        RehashRecord::updating(function ($model) {
            $model->secret = 'late replacement';
        });

        $this->assertFalse($record->rehashAttributes(['pin' => '0', 'secret' => 'example']));
        $this->assertSame($original, $record->getAttributes());
        $this->assertSame($original, $record->fresh()->getAttributes());
    }

    /** Reject unsaved models before resolving a hasher, even with a key and clean attributes. */
    public function testUnsavedModelCannotBeRehashed(): void
    {
        $record = new RehashRecord();
        $original = ['id' => 2, 'secret' => $this->record->secret, 'pin' => $this->record->pin];
        $record->setRawAttributes($original, true);
        RehashRecord::saving(function () {
            $this->fail('Rehashing an unsaved model must not trigger a save.');
        });

        $values = ['secret' => 'example', 'pin' => '0'];
        foreach ([false, true] as $force) {
            $this->assertFalse($record->canRehash('secret', 'example', $force));
            $this->assertFalse($record->rehashAttributes($values, $force));
            $this->assertFalse($record->rehashVerifiedAttributes($values, force: $force));
        }
        $this->assertSame($original, $record->getAttributes());
        $this->assertSame(1, RehashRecord::count());
    }

    /** Disabled automatic hashing cannot protect a listener's replacement. */
    public function testDisabledHashingRejectsUnhashedReplacement(): void
    {
        $record = $this->record;
        $original = $record->secret;
        $record->setHashing(false);
        RehashRecord::saving(function ($model) {
            $model->secret = 'replacement';
        });

        $this->assertFalse($record->rehashVerifiedAttributes(['secret' => 'example']));
        $this->assertSame($original, $record->fresh()->secret);
        $this->assertFalse($record->getHashing());
    }

    /** Eloquent can report a successful save without issuing an update. */
    public function testRestoringTheOriginalHashDoesNotReportAnUpgrade(): void
    {
        $record = $this->record;
        $original = $record->secret;
        RehashRecord::saving(function ($model) {
            $model->secret = $model->getRawOriginal('secret');
        });

        $this->assertFalse($record->rehashAttributes(['secret' => 'example'], true));
        $this->assertSame($original, $record->fresh()->secret);
    }

    /** A failed temporary override must not change how a later save hashes input. */
    public function testTemporaryHashingOverridesAreRestoredAfterExceptions(): void
    {
        $record = $this->record;
        RehashRecord::saving(function () {
            throw new RuntimeException('save failed');
        });

        foreach (['saveWithoutHashing' => true, 'saveWithHashing' => false] as $method => $initial) {
            $record->setHashing($initial);
            try {
                $record->$method();
                $this->fail('The save exception must propagate.');
            } catch (RuntimeException $exception) {
                $this->assertSame('save failed', $exception->getMessage());
            }
            $this->assertSame($initial, $record->getHashing());
        }
    }

    /** A listener's edits must respect the same column filter as ordinary updates. */
    public function testRehashRespectsFilteredUpdateColumns(): void
    {
        $record = FilteredRehashRecord::findOrFail(1);
        $record->setHasher($this->record->getHasher());
        FilteredRehashRecord::saving(function ($model) {
            $model->label = 'excluded';
        });

        $this->assertTrue($record->rehashAttributes(['pin' => '0']));
        $saved = $record->fresh();
        $this->assertNull($saved->label);
        $this->assertFalse($record->needsRehash($saved->pin));
    }

    /** A filtered hash must not leave the rest of the batch marked as successful. */
    public function testFilteredHashCancelsTheEntireRehash(): void
    {
        $record = FilteredRehashRecord::findOrFail(1);
        $record->setHasher($this->record->getHasher());
        $original = $record->getAttributes();

        $this->assertFalse($record->rehashAttributes(['pin' => '0', 'secret' => 'example']));
        $this->assertSame($original, $record->getAttributes());
        $this->assertSame($original, $record->fresh()->getAttributes());
    }

    /** A reset between verification and the update must cancel the entire batch. */
    public function testConcurrentResetPreventsBothHashUpdates(): void
    {
        $record = $this->record;
        $original = $record->getAttributes();
        $replacement = $record->hash('replacement');
        RehashRecord::updating(function () use ($replacement) {
            RehashRecord::query()->whereKey(1)->update(['secret' => $replacement]);
        });
        RehashRecord::updated(function () {
            $this->fail('A conflicting rehash must not fire updated.');
        });

        $this->assertFalse($record->rehashAttributes(['pin' => '0', 'secret' => 'example']));
        $this->assertSame($original, $record->getAttributes());
        $saved = $record->fresh();
        $this->assertSame($replacement, $saved->secret);
        $this->assertSame($original['pin'], $saved->pin);
    }

    /** A missing row cannot receive a replacement hash. */
    public function testDeletedRecordReturnsFalse(): void
    {
        RehashRecord::query()->whereKey(1)->delete();
        $this->assertFalse($this->record->rehashAttributes(['secret' => 'example']));
        $this->assertFalse($this->record->isDirty());
    }

    /** A vetoed update must leave both the model and database unchanged. */
    public function testCancelledSaveRestoresBothHashes(): void
    {
        $record = $this->record;
        $original = $record->getAttributes();
        RehashRecord::updating(fn () => false);
        $this->assertFalse($record->rehashAttributes(['pin' => '0', 'secret' => 'example']));
        $this->assertSame($original, $record->getAttributes());
        $this->assertSame($original, $record->fresh()->getAttributes());
        $this->assertFalse($record->isDirty());
    }

    /** A failed update must restore the original values and hashing configuration. */
    public function testExceptionRestoresConfigurationAndOriginalValues(): void
    {
        $record = $this->record;
        $original = $record->getAttributes();
        RehashRecord::updating(function () {
            throw new RuntimeException('save failed');
        });
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('save failed');
        try {
            $record->rehashAttributes(['pin' => '0', 'secret' => 'example']);
        } finally {
            $this->assertSame(['pin', 'secret', 'unused'], $record->getHashable());
            $this->assertSame($original, $record->getAttributes());
        }
    }
}

class RehashRecord extends Model implements HashingModelInterface
{
    use HashingModelTrait;

    public $timestamps = false;
    protected $table = 'records';
    protected $hashable = ['pin', 'secret', 'unused'];
}

class FilteredRehashRecord extends RehashRecord
{
    /** Exclude a regular field and a hashable field from database updates. */
    protected function getDirtyForUpdate()
    {
        $dirty = parent::getDirtyForUpdate();
        unset($dirty['label'], $dirty['secret']);

        return $dirty;
    }
}
