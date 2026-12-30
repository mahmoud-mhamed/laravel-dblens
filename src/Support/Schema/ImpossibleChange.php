<?php

namespace MahmoudMhamed\DbLens\Support\Schema;

/** A statement MySQL would refuse, such as dropping a key that isn't there. */
final class ImpossibleChange extends \RuntimeException {}
