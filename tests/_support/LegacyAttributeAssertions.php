<?php

/**
 * Replacement for the assertAttribute*() assertions removed from PHPUnit 9.
 *
 * The existing tests check the internal state of entities through these
 * assertions. This trait keeps them working unchanged on current PHPUnit
 * versions by reading the attribute through reflection.
 */
trait LegacyAttributeAssertions
{
    /**
     * Returns the value of an attribute of an object, whatever its visibility.
     *
     * @param object|string $classOrObject
     * @param string        $attributeName
     *
     * @return mixed
     */
    public static function readAttribute($classOrObject, $attributeName)
    {
        $class = new \ReflectionClass($classOrObject);

        while ($class) {
            if ($class->hasProperty($attributeName)) {
                $property = $class->getProperty($attributeName);

                if (\PHP_VERSION_ID < 80100) {
                    $property->setAccessible(true);
                }

                return $property->isStatic()
                    ? $property->getValue()
                    : $property->getValue($classOrObject);
            }

            $class = $class->getParentClass();
        }

        if (\is_object($classOrObject) && \property_exists($classOrObject, $attributeName)) {
            return $classOrObject->$attributeName;
        }

        throw new \InvalidArgumentException(\sprintf('Attribute "%s" not found.', $attributeName));
    }

    public static function assertAttributeEquals($expected, $attributeName, $classOrObject, $message = '')
    {
        static::assertEquals($expected, static::readAttribute($classOrObject, $attributeName), $message);
    }

    public static function assertAttributeNotEquals($expected, $attributeName, $classOrObject, $message = '')
    {
        static::assertNotEquals($expected, static::readAttribute($classOrObject, $attributeName), $message);
    }

    public static function assertAttributeSame($expected, $attributeName, $classOrObject, $message = '')
    {
        static::assertSame($expected, static::readAttribute($classOrObject, $attributeName), $message);
    }

    public static function assertAttributeNotSame($expected, $attributeName, $classOrObject, $message = '')
    {
        static::assertNotSame($expected, static::readAttribute($classOrObject, $attributeName), $message);
    }

    public static function assertAttributeInstanceOf($expected, $attributeName, $classOrObject, $message = '')
    {
        static::assertInstanceOf($expected, static::readAttribute($classOrObject, $attributeName), $message);
    }

    public static function assertAttributeEmpty($attributeName, $classOrObject, $message = '')
    {
        static::assertEmpty(static::readAttribute($classOrObject, $attributeName), $message);
    }

    public static function assertAttributeNotEmpty($attributeName, $classOrObject, $message = '')
    {
        static::assertNotEmpty(static::readAttribute($classOrObject, $attributeName), $message);
    }

    public static function assertAttributeCount($expectedCount, $attributeName, $classOrObject, $message = '')
    {
        static::assertCount($expectedCount, static::readAttribute($classOrObject, $attributeName), $message);
    }

    public static function assertAttributeContains($needle, $attributeName, $classOrObject, $message = '')
    {
        static::assertContains($needle, static::readAttribute($classOrObject, $attributeName), $message);
    }
}
