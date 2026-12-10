<?php

it('melaporkan layanan dan database sehat', function () {
    $this->getJson('/api/v1/health')
        ->assertOk()
        ->assertJsonPath('status', 'ok')
        ->assertJsonPath('database', 'ok')
        ->assertJsonStructure(['status', 'database', 'time']);
});
