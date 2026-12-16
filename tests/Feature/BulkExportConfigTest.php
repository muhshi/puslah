<?php

it('sets database queue retry_after higher than bulk export timeout', function () {
    expect((int) config('queue.connections.database.retry_after'))->toBeGreaterThanOrEqual(660);
});
