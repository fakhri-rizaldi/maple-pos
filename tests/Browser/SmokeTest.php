<?php

// Task 2 replaces the starter login text with "Welcome back".
it('shows the login page', function () {
    visit('/')->assertSee('Log in to your account');
});
