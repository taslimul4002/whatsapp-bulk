import * as React from 'react';
import { Slot } from '@radix-ui/react-slot';
import { cva, type VariantProps } from 'class-variance-authority';
import { cn } from '@/lib/utils';

const buttonVariants = cva('inline-flex items-center justify-center gap-2 rounded-xl text-sm font-medium transition-all disabled:pointer-events-none disabled:opacity-50 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-primary/20 focus-visible:ring-offset-2 focus-visible:ring-offset-background', {
    variants: {
        variant: {
            default: 'bg-primary text-primary-foreground shadow-sm hover:bg-primary/90',
            outline: 'border border-border/80 bg-card shadow-sm hover:border-border hover:bg-muted/70',
            ghost: 'text-muted-foreground hover:bg-muted/80 hover:text-foreground',
        },
        size: {
            default: 'h-10 px-4',
            icon: 'h-10 w-10',
        },
    },
    defaultVariants: { variant: 'default', size: 'default' },
});

type ButtonProps = React.ComponentProps<'button'> & VariantProps<typeof buttonVariants> & { asChild?: boolean };

export function Button({ className, variant, size, asChild, ...props }: ButtonProps) {
    const Component = asChild ? Slot : 'button';
    return <Component className={cn(buttonVariants({ variant, size, className }))} {...props} />;
}
