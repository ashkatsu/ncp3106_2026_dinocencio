// SegBin hardware layer: RFID, lid servos, lid sensors, obstruction check, ultrasonic sensors, deposit sensor.
// Every function here is a PLACEHOLDER until the hardware is chosen, wired and tested. Placeholders never report a
// physical event that did not happen: no card is "read", no lid is "closed", no deposit is "detected".
#pragma once
#include <Arduino.h>

#define HW_CAT_COUNT 3
extern const char* const HW_CATS[HW_CAT_COUNT];   // "bio", "non", "rec" (server compartment codes)
int hw_cat_index(const char* code);               // -1 if unknown

enum class LidPos { Unknown, Open, Closed };
enum class HwResult { Ok, Failed, NotConfigured };
const char* lid_pos_name(LidPos p);               // "unknown" / "open" / "closed" (server values)

void hw_begin();                                   // set up enabled features, collect configuration faults
int  hw_faults(const char** out, int max);         // short fault codes for the heartbeat ([a-z0-9_], <= 40 chars)

// RFID: true once per new card presented; uid is written in the representation the cards were registered with.
bool hw_rfid_read(char* uid, size_t len);

// Lids. hw_actuators_ready(): servos enabled, pins set and a real driver present. Without it the bin does not fetch commands.
bool     hw_actuators_ready();
HwResult hw_lid_open(int cat);
HwResult hw_lid_close(int cat);
bool     hw_lid_sensor_ready();
LidPos   hw_lid_position(int cat);                 // from a SENSOR only; Unknown without one
const char* hw_lid_position_source();              // "" without a lid sensor
bool     hw_obstruction_clear(int cat);            // false when it cannot be checked (never close onto the unknown)

// Ultrasonic: number of raw distance samples (cm) written to out, or 0 with *err set to a short code.
bool hw_ultrasonic_ready();
int  hw_ultrasonic_sample(int cat, float* out, int max, const char** err);

// Deposit sensor: true when the sensor saw an item enter compartment cat. Evidence only (server decides trust).
bool hw_deposit_sensor_ready();
bool hw_deposit_detected(int cat);
const char* hw_deposit_source();

// Feedback for the student (display / LED / buzzer not decided): prints to Serial for now.
void hw_show(const char* code, const char* message);
