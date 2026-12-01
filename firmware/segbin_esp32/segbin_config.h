// Picks the configuration: config.h (your private copy) if it exists, otherwise the template, so the sketch always
// compiles. With the template the firmware starts, prints what to do, and never connects (SEGBIN_CONFIG_IS_EXAMPLE).
#pragma once
#if __has_include("config.h")
#include "config.h"
#else
#warning "config.h not found: building with config.example.h placeholders (the device will not connect). See firmware/README.md."
#include "config.example.h"
#endif
