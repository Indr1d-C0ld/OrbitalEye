<?php

/** Troppi lavori non ancora finiti: vedi Job::MAX_ACTIVE. */
final class JobQueueFull extends RuntimeException
{
}
