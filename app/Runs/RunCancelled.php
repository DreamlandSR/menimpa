<?php

namespace App\Runs;

use RuntimeException;

/** Dilempar RunContext saat run dibatalkan pengguna (atau digantikan) di tengah pengerjaan. */
class RunCancelled extends RuntimeException {}
