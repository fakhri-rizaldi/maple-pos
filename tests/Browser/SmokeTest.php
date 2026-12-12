<?php

it('shows the login page', function () {
    visit('/')->assertSee('Welcome back');
});
