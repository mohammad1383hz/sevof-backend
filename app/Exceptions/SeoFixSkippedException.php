<?php

namespace App\Exceptions;

use RuntimeException;

/** این ایراد از اینجا رفع‌شدنی نیست (مثلاً آدرس بایگانی یا صفحه‌ی دوم یک فهرست)؛ خطا نیست، رد می‌شود. */
class SeoFixSkippedException extends RuntimeException {}
