<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
$routes->get('/', 'Home::index');

// Login and password reset (open to everyone, see the auth filter in Config\Filters)
$routes->get('login', 'Auth::loginForm');
$routes->post('login', 'Auth::login');
$routes->post('logout', 'Auth::logout');
$routes->get('password/forgot', 'Auth::forgotForm');
$routes->post('password/forgot', 'Auth::forgot');
$routes->get('password/reset/(:segment)', 'Auth::resetLink/$1');
$routes->get('password/reset', 'Auth::resetForm');
$routes->post('password/reset', 'Auth::reset');
$routes->get('account', 'Auth::account');
$routes->post('account/password', 'Auth::sendOwnLink');

// HTML
$routes->get('import', 'Import::index');
$routes->post('import/analyze', 'Import::analyze');
$routes->get('import/(:num)', 'Import::show/$1');
$routes->post('import/(:num)/commit', 'Import::commit/$1');
$routes->post('import/(:num)/refresh', 'Import::refresh/$1');

$routes->get('profiles', 'Profiles::index');
$routes->get('profiles/new', 'Profiles::new');
$routes->post('profiles', 'Profiles::create');
$routes->get('profiles/(:num)/edit', 'Profiles::edit/$1');
$routes->post('profiles/(:num)', 'Profiles::update/$1');
$routes->post('profiles/(:num)/delete', 'Profiles::delete/$1');
$routes->post('profiles/(:num)/test', 'Profiles::test/$1');
$routes->post('profiles/(:num)/order', 'Profiles::order/$1');

$routes->get('runs', 'Runs::index');

$routes->get('banks', 'Banks::index');
$routes->post('banks/auth', 'Banks::auth');
$routes->get('banks/callback', 'Banks::callback');
$routes->get('callback', 'Banks::callback');   // redirect URL registered by the first Enable Banking script
$routes->post('banks/code', 'Banks::code');
$routes->post('banks/accounts/(:num)', 'Banks::account/$1');

$routes->get('splitwise', 'Splitwise::index');
$routes->get('splitwise/settings', 'Splitwise::settings');
$routes->post('splitwise/settings', 'Splitwise::saveSettings');
$routes->post('splitwise/analyze', 'Splitwise::analyze');
$routes->get('splitwise/(:num)', 'Splitwise::show/$1');
$routes->post('splitwise/(:num)/commit', 'Splitwise::commit/$1');
$routes->post('splitwise/(:num)/refresh', 'Splitwise::refresh/$1');

// JSON API (future React frontend)
$routes->group('api', ['namespace' => 'App\Controllers\Api'], static function (RouteCollection $routes): void {
    $routes->get('plans', 'Plans::index');
    $routes->get('plans/(:segment)/accounts', 'Plans::accounts/$1');
    $routes->get('banks/accounts', 'Banks::accounts');
    $routes->resource('profiles', ['controller' => 'Profiles', 'only' => ['index', 'show', 'create', 'update', 'delete']]);
    $routes->get('runs', 'Import::index');
    $routes->post('import/analyze', 'Import::analyze');
    $routes->get('import/(:num)', 'Import::show/$1');
    $routes->post('import/(:num)/commit', 'Import::commit/$1');
    $routes->post('import/(:num)/refresh', 'Import::refresh/$1');
});
