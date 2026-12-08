<?php
declare(strict_types=1);

logout_user();
flash('You\'re signed out.');
redirect('/login');
